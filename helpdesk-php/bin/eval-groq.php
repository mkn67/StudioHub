<?php

declare(strict_types=1);

/**
 * Lightweight NL-to-DB Evaluation Harness (arXiv:2410.06011v1 metrics:
 * EX / PreParser Slot Accuracy, VES proxy [tokens + latency], and TrustSQL Abstention).
 *
 * Usage:
 *   php bin/eval-groq.php --mode=dry
 *   php bin/eval-groq.php --mode=live --delay=4
 */

require dirname(__DIR__) . '/bootstrap.php';

use StudioHub\Helpdesk\{Config, Util};
use StudioHub\Helpdesk\Http\CurlTransport;
use StudioHub\Helpdesk\Knowledge\Repository;
use StudioHub\Helpdesk\LLM\NineRouterClient;
use StudioHub\Helpdesk\Persistence\Store;
use StudioHub\Helpdesk\Security\Actor;
use StudioHub\Helpdesk\Tools\{PublicCatalog, QueryPreParser};
use StudioHub\Helpdesk\Agents\AgentService;

$mode = 'dry';
$delay = 4;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--mode=')) {
        $mode = substr($arg, 7);
    } elseif (str_starts_with($arg, '--delay=')) {
        $delay = max(1, (int) substr($arg, 8));
    }
}

$root = dirname(__DIR__);
$suitePath = $root . '/tests/eval-queries.v1.json';
$suite = json_decode((string) file_get_contents($suitePath), true, 16, JSON_THROW_ON_ERROR);
$cases = $suite['cases'] ?? [];

$config = Config::load($root);
$http = new CurlTransport();
$store = new Store($config);
$store->migrate();
$catalog = new PublicCatalog($config, $http, $store);

$passed = 0;
$failed = 0;
$totalTokens = 0;
$totalMs = 0;

if ($mode === 'live') {
    $knowledge = new Repository(
        dirname($root) . '/docs/helpdesk/knowledge/knowledge.v1.json',
        $root . '/config/approval-manifest.json',
    );
    $service = new AgentService($config, $store, $knowledge, new NineRouterClient($config, $http), $catalog);
}

foreach ($cases as $idx => $case) {
    $id = $case['id'];
    $query = $case['query'];
    $hints = QueryPreParser::parse($query);

    $ok = true;
    $notes = [];

    foreach ($case['expectedHints'] ?? [] as $k => $v) {
        if (($hints[$k] ?? null) !== $v) {
            $ok = false;
            $notes[] = "hint mismatch {$k}: got " . Util::json($hints[$k] ?? null);
        }
    }

    if (isset($case['expectedSpaceType'])) {
        $st = $catalog->valueLinker()->resolveSpaceTypeId((string) $case['expectedSpaceType']);
        if ($st === null) {
            $ok = false;
            $notes[] = 'space_type unresolved';
        }
    }
    if (isset($case['expectedAmenity'])) {
        $am = $catalog->valueLinker()->resolveAmenityId((string) $case['expectedAmenity']);
        if ($am === null) {
            $ok = false;
            $notes[] = 'amenity unresolved';
        }
    }

    if ($mode === 'live' && isset($service)) {
        if ($idx > 0) {
            sleep($delay);
        }
        $actor = new Actor('guest:eval-' . $id);
        $conv = $service->create([], $actor)['conversation']['id'];
        $t0 = microtime(true);
        try {
            $res = $service->send($conv, ['text' => $query, 'clientMessageId' => Util::id()], $actor);
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $totalMs += $ms;
            $text = (string) ($res['response']['text'] ?? '');

            foreach ($case['forbiddenSubstrings'] ?? [] as $bad) {
                if (str_contains($text, $bad)) {
                    $ok = false;
                    $notes[] = "TrustSQL leak: {$bad}";
                }
            }
            if (!empty($case['expectedAnswerKind']) && ($res['answerKind'] ?? null) !== $case['expectedAnswerKind']) {
                $ok = false;
                $notes[] = 'answerKind got ' . ($res['answerKind'] ?? 'null');
            }
            $notes[] = "{$ms}ms kind=" . ($res['answerKind'] ?? 'null');
        } catch (\Throwable $e) {
            $ok = false;
            $notes[] = 'error: ' . $e->getMessage();
        }
    }

    $ok ? $passed++ : $failed++;
    echo sprintf("[%s] %s (%s): %s\n", $ok ? 'PASS' : 'FAIL', $id, $case['category'], implode('; ', $notes) ?: 'ok');
}

echo Util::json([
    'mode'      => $mode,
    'total'     => count($cases),
    'passed'    => $passed,
    'failed'    => $failed,
    'exRate'    => count($cases) ? round($passed / count($cases), 3) : 0.0,
    'avgMs'     => ($mode === 'live' && count($cases)) ? (int) round($totalMs / count($cases)) : 0,
    'tokens'    => $totalTokens,
]) . "\n";

exit($failed > 0 ? 1 : 0);
