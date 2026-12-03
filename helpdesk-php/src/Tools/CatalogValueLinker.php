<?php

declare(strict_types=1);

namespace StudioHub\Helpdesk\Tools;

use StudioHub\Helpdesk\Persistence\Store;
use StudioHub\Helpdesk\Retrieval\LexicalRetriever;

/**
 * Schema & DB Value Linker (inspired by Tool-SQL Value Retriever & RESDSQL):
 * resolves Vietnamese natural-language terms and synonyms to real DB IDs
 * from /api/space-types and /api/amenities without spending LLM tokens.
 */
final class CatalogValueLinker
{
    private const CACHE_ID = 'catalog_lookup_v1';
    private const CACHE_TTL_SECONDS = 300;

    /** @var array<int, array{space_type_id:int, name:string, description:?string}>|null */
    private ?array $spaceTypes = null;

    /** @var array<int, array{amenity_id:int, name:string}>|null */
    private ?array $amenities = null;

    /** Synonym buckets keyed by normalized DB target phrases. */
    private const SPACE_TYPE_SYNONYMS = [
        'cyclorama'   => ['san pham', 'chup san pham', 'vo cuc', 'phong trang', 'chan dung', 'cyclorama'],
        'lookbook'    => ['lookbook', 'thoi trang', 'fashion', 'chup mau', 'mac thu', 'catalog'],
        'podcast'     => ['podcast', 'talkshow', 'phong van', 'dam thoai', 'creator'],
        'concept'     => ['concept', 'boi canh', 'vintage', 'han quoc', 'industrial', 'set design', 'decor'],
        'green screen'=> ['phong xanh', 'green screen', 'chroma', 'vfx', 'ky xao', 'tach nen'],
        'soundstage'  => ['quay phim', 'phim truong', 'soundstage', 'tvc', 'dien anh', 'loi thoai'],
        'workshop'    => ['workshop', 'su kien', 'lop hoc', 'ra mat', 'trien lam', 'hoi thao'],
        'livestream'  => ['livestream', 'ban hang', 'e commerce', 'live stream', 'chot don', 'thuong mai'],
        'recording'   => ['thu am', 'recording', 'hat', 'vocal', 'nhac cu', 'long tieng', 'studio nhac'],
    ];

    private const AMENITY_SYNONYMS = [
        'dieu hoa'    => ['dieu hoa', 'may lanh', '4hp', 'mat me', 'aircon'],
        'cach am'     => ['cach am', 'chong on', 'stc 55', 'yen tinh'],
        'dau xe'      => ['dau xe', 'gui xe', 'o to', 'xe hoi', 'xe may', 'parking'],
        'thay do'     => ['thay do', 'makeup', 'trang diem', 'phong thay do'],
        'led hollywood'=> ['den guong', 'guong led', 'hollywood'],
        'ban ui'      => ['ban ui', 'ban la', 'hoi nuoc'],
        'lan'         => ['mang lan', 'day mang', 'lan rieng', 'ket noi day'],
        'wifi'        => ['wifi', 'wi fi', 'internet', 'mang nhanh'],
        'booth'       => ['booth thu am', 'loa kiem am', 'phong thu nho'],
        'treo den'    => ['he thong treo den', 'treo den', 'phong xanh'],
        'dao cu'      => ['dao cu', 'props', 'boi canh chup'],
        'ban ghe'     => ['ban ghe', 'ghe xep', 'cho ngoi'],
        'pantry'      => ['pantry', 'tra cafe', 'ca phe', 'nuoc uong', 'mien phi'],
    ];

    public function __construct(
        private PublicCatalog $catalog,
        private ?Store $store = null,
    ) {
    }

    public function resolveSpaceTypeId(string $raw): ?int
    {
        $needle = LexicalRetriever::normalize($raw);
        if ($needle === '') {
            return null;
        }

        $rows = $this->loadSpaceTypes();
        if ($rows === []) {
            return null;
        }

        return $this->bestMatch(
            $needle,
            $rows,
            'space_type_id',
            ['name', 'description', 'category'],
            self::SPACE_TYPE_SYNONYMS,
        );
    }

    public function resolveAmenityId(string $raw): ?int
    {
        $needle = LexicalRetriever::normalize($raw);
        if ($needle === '') {
            return null;
        }

        $rows = $this->loadAmenities();
        if ($rows === []) {
            return null;
        }

        return $this->bestMatch(
            $needle,
            $rows,
            'amenity_id',
            ['name'],
            self::AMENITY_SYNONYMS,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $fields
     * @param array<string, string[]> $synonymGroups
     */
    private function bestMatch(string $needle, array $rows, string $idField, array $fields, array $synonymGroups): ?int
    {
        $expandedNeedles = [$needle];
        foreach ($synonymGroups as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                if (str_contains($needle, $alias) || str_contains($alias, $needle)) {
                    $expandedNeedles[] = $canonical;
                    break;
                }
            }
        }

        $bestId = null;
        $bestScore = 0;

        foreach ($rows as $row) {
            $id = $row[$idField] ?? null;
            if (!is_int($id) && !(is_numeric($id) && (int) $id > 0)) {
                continue;
            }
            $id = (int) $id;

            $haystackParts = [];
            foreach ($fields as $f) {
                if (is_string($row[$f] ?? null) && $row[$f] !== '') {
                    $haystackParts[] = LexicalRetriever::normalize($row[$f]);
                }
            }
            $primaryName = $haystackParts[0] ?? '';
            $haystack = implode(' ', $haystackParts);
            if ($haystack === '') {
                continue;
            }

            $score = 0;
            if ($primaryName === $needle) {
                $score += 100;
            } elseif ($primaryName !== '' && str_contains($primaryName, $needle)) {
                $score += 60;
            }

            foreach ($expandedNeedles as $idx => $term) {
                if ($term === '') {
                    continue;
                }
                $weight = $idx === 0 ? 40 : 35;
                if (str_contains($primaryName, $term)) {
                    $score += $weight;
                } elseif (str_contains($haystack, $term)) {
                    $score += (int) ($weight / 2);
                }
            }

            $tokens = array_values(array_filter(explode(' ', $needle), static fn (string $t): bool => strlen($t) >= 2));
            foreach ($tokens as $t) {
                if (str_contains($primaryName, $t)) {
                    $score += 12;
                } elseif (str_contains($haystack, $t)) {
                    $score += 5;
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = $id;
            }
        }

        return $bestScore >= 24 ? $bestId : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadSpaceTypes(): array
    {
        if ($this->spaceTypes !== null) {
            return $this->spaceTypes;
        }
        $this->hydrateFromStoreOrApi();

        return $this->spaceTypes ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadAmenities(): array
    {
        if ($this->amenities !== null) {
            return $this->amenities;
        }
        $this->hydrateFromStoreOrApi();

        return $this->amenities ?? [];
    }

    private function hydrateFromStoreOrApi(): void
    {
        if ($this->store !== null) {
            $cached = $this->store->get('helpdesk_records', self::CACHE_ID);
            if ($cached !== null && ($cached['expires'] ?? 0) > time()) {
                $decoded = json_decode((string) ($cached['payload'] ?? ''), true);
                if (is_array($decoded['spaceTypes'] ?? null) && is_array($decoded['amenities'] ?? null)) {
                    $this->spaceTypes = $decoded['spaceTypes'];
                    $this->amenities = $decoded['amenities'];

                    return;
                }
            }
        }

        $spaceTypes = [];
        $amenities = [];
        try {
            $rawTypes = $this->catalog->get('/space-types');
            if (array_is_list($rawTypes)) {
                $spaceTypes = $rawTypes;
            }
        } catch (\Throwable) {
            // Degrade cleanly if lookup API is unavailable or unmocked.
        }

        try {
            $rawAmenities = $this->catalog->get('/amenities');
            if (array_is_list($rawAmenities)) {
                $amenities = $rawAmenities;
            }
        } catch (\Throwable) {
            // Degrade cleanly if lookup API is unavailable or unmocked.
        }

        $this->spaceTypes = $spaceTypes;
        $this->amenities = $amenities;

        if ($this->store !== null && ($spaceTypes !== [] || $amenities !== [])) {
            try {
                $this->store->put(
                    'helpdesk_records',
                    self::CACHE_ID,
                    ['spaceTypes' => $spaceTypes, 'amenities' => $amenities],
                    ['kind' => 'lookup_cache'],
                    self::CACHE_TTL_SECONDS,
                );
            } catch (\Throwable) {
                // Caching must never break a live catalog search.
            }
        }
    }
}
