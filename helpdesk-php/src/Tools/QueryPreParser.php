<?php

declare(strict_types=1);

namespace StudioHub\Helpdesk\Tools;

use StudioHub\Helpdesk\Retrieval\LexicalRetriever;

/**
 * Deterministic 0-token Vietnamese pre-parser (DIN-SQL slot extraction + SC-prompt).
 * Extracts unambiguous numeric, currency, district, area, sort and comparison hints
 * to cut Groq misparses and multi-turn retries.
 */
final class QueryPreParser
{
    /**
     * @return array<string, mixed>
     */
    public static function parse(string $text): array
    {
        $norm = LexicalRetriever::normalize($text);
        if ($norm === '') {
            return [];
        }

        $hints = [];

        // 1. Vietnamese currency shorthands: "1tr2", "duoi 400k", "1.5 trieu", "tu 250k"
        if (preg_match('/\b(\d+)\s*tr\s*(\d{1,2})\b/u', $norm, $m)) {
            $frac = strlen($m[2]) === 1 ? ((int) $m[2]) * 100000 : ((int) $m[2]) * 10000;
            $val = ((int) $m[1]) * 1000000 + $frac;
            if (preg_match('/\b(?:tu|tren|>=?)\s*\d+\s*tr/u', $norm)) {
                $hints['min_price'] = $val;
            } else {
                $hints['max_price'] = $val;
            }
        } elseif (preg_match('/\b(?:duoi|toi da|khong qua|<=?|tam|khoang|ngan sach)\s*(\d+(?:[.,]\d+)?)\s*(tr(?:ieu)?|cu|k|nghin|ngan)\b/u', $norm, $m)) {
            $val = self::toVnd($m[1], $m[2]);
            if ($val > 0) {
                $hints['max_price'] = $val;
            }
        } elseif (preg_match('/\b(?:tu|tren|>=?)\s*(\d+(?:[.,]\d+)?)\s*(tr(?:ieu)?|cu|k|nghin|ngan)\b/u', $norm, $m)) {
            $val = self::toVnd($m[1], $m[2]);
            if ($val > 0) {
                $hints['min_price'] = $val;
            }
        }

        // 2. Minimum area in m2: "tu 50m2", "tren 60 m2", ">= 45 met vuong"
        if (preg_match('/\b(?:tu|tren|rong|toi thieu|>=?)?\s*(\d{2,4})\s*(?:m2|m\^2|met vuong)\b/u', $norm, $m)) {
            $area = (int) $m[1];
            if ($area >= 5 && $area <= 5000) {
                $hints['min_area'] = $area;
            }
        }

        // 3. Capacity / people count: "cho 8 nguoi", "nhom 6 ban", "ekip 12 nguoi"
        if (preg_match('/\b(?:cho|nhom|ekip|khoang|tam|suc chua|toi thieu)?\s*(\d{1,3})\s*(?:nguoi|khach|ban|thanh vien|pax)\b/u', $norm, $m)) {
            $people = (int) $m[1];
            if ($people >= 1 && $people <= 100) {
                $hints['people'] = $people;
            }
        }

        // 4. District shorthand normalization
        if (preg_match('/\bq(?:uan)?\.?\s*(\d{1,2})\b/u', $norm, $m)) {
            $hints['district'] = 'Quận ' . (int) $m[1];
        } else {
            foreach ([
                'binh thanh' => 'Bình Thạnh',
                'phu nhuan'  => 'Phú Nhuận',
                'thu duc'    => 'Thủ Đức',
                'tan binh'   => 'Tân Bình',
                'tan phu'    => 'Tân Phú',
                'go vap'     => 'Gò Vấp',
                'binh tan'   => 'Bình Tân',
            ] as $needle => $canonical) {
                if (str_contains($norm, $needle)) {
                    $hints['district'] = $canonical;
                    break;
                }
            }
        }

        // 5. Rate unit intent
        if (preg_match('/\b(?:theo ngay|ca ngay|\/ngay)\b/u', $norm)) {
            $hints['rate_unit'] = 'day';
        } elseif (preg_match('/\b(?:nua ngay)\b/u', $norm)) {
            $hints['rate_unit'] = 'half_day';
        } elseif (preg_match('/\b(?:theo buoi|\/buoi|1 buoi)\b/u', $norm)) {
            $hints['rate_unit'] = 'session';
        } elseif (preg_match('/\b(?:theo tuan|\/tuan)\b/u', $norm)) {
            $hints['rate_unit'] = 'week';
        } elseif (preg_match('/\b(?:theo thang|\/thang)\b/u', $norm)) {
            $hints['rate_unit'] = 'month';
        }

        // 6. Sort intent
        if (preg_match('/\b(?:re nhat|gia re|thap nhat|gia tang)\b/u', $norm)) {
            $hints['sort'] = 'price_asc';
        } elseif (preg_match('/\b(?:dat nhat|cao cap nhat|gia cao)\b/u', $norm)) {
            $hints['sort'] = 'price_desc';
        } elseif (preg_match('/\b(?:rong nhat|dien tich lon nhat|to nhat)\b/u', $norm)) {
            $hints['sort'] = 'area_desc';
        } elseif (preg_match('/\b(?:nhieu nguoi nhat|suc chua lon nhat)\b/u', $norm)) {
            $hints['sort'] = 'capacity_desc';
        }

        // 7. Explicit room comparison signal
        if (preg_match('/\b(?:so sanh|khac nhau|nen chon .* hay)\b/u', $norm)) {
            $hints['compare_intent'] = true;
        }

        // 8. Date & time hints in Asia/Ho_Chi_Minh for Chat-to-Checkout
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        $now = new \DateTimeImmutable('now', $tz);
        if (str_contains($norm, 'ngay mai')) {
            $hints['date'] = $now->modify('+1 day')->format('Y-m-d');
        } elseif (str_contains($norm, 'ngay kia')) {
            $hints['date'] = $now->modify('+2 days')->format('Y-m-d');
        } elseif (str_contains($norm, 'hom nay')) {
            $hints['date'] = $now->format('Y-m-d');
        } elseif (preg_match('/\b(\d{1,2})[\/-](\d{1,2})(?:[\/-](\d{4}))?\b/', $norm, $dm)) {
            $year = !empty($dm[3]) ? (int) $dm[3] : (int) $now->format('Y');
            if (checkdate((int) $dm[2], (int) $dm[1], $year)) {
                $hints['date'] = sprintf('%04d-%02d-%02d', $year, (int) $dm[2], (int) $dm[1]);
            }
        }
        if (preg_match('/\b(?:tu\s+)?(\d{1,2})(?:h|:(\d{2}))\s*(?:den|-|toi)\s*(\d{1,2})(?:h|:(\d{2}))\b/', $norm, $tm)) {
            $sh = (int) $tm[1];
            $sm = isset($tm[2]) && $tm[2] !== '' ? (int) $tm[2] : 0;
            $eh = (int) $tm[3];
            $em = isset($tm[4]) && $tm[4] !== '' ? (int) $tm[4] : 0;
            if ($sh >= 0 && $sh <= 23 && $eh <= 24 && ($eh > $sh || ($eh === $sh && $em > $sm))) {
                $hints['start_hhmm'] = sprintf('%02d:%02d:00', $sh, $sm);
                $hints['end_hhmm'] = sprintf('%02d:%02d:00', $eh, $em);
            }
        }

        return $hints;
    }

    private static function toVnd(string $numRaw, string $unit): int
    {
        $num = (float) str_replace(',', '.', $numRaw);
        $u = strtolower($unit);
        $mult = str_starts_with($u, 'tr') || $u === 'cu' ? 1000000 : 1000;

        return (int) round($num * $mult);
    }
}
