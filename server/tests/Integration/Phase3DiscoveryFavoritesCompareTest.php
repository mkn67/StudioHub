<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Discovery\DiscoveryService;
use PDO;
use PHPUnit\Framework\TestCase;

final class Phase3DiscoveryFavoritesCompareTest extends TestCase
{
    private PDO $pdo;
    private DiscoveryService $discovery;

    protected function setUp(): void
    {
        parent::setUp();
        if (($_ENV['DB_NAME'] ?? getenv('DB_NAME')) !== 'studio_backend_test') {
            $this->markTestSkipped('Run against the isolated studio_backend_test database.');
        }

        $this->pdo = Db::getConnection();
        $this->discovery = new DiscoveryService();
    }

    private function createFreshCustomer(string $prefix): int
    {
        $email = "{$prefix}." . bin2hex(random_bytes(4)) . '@studio.local';
        $roleId = (int) $this->pdo->query("SELECT role_id FROM roles WHERE role_name = 'customer'")->fetchColumn();
        $ins = $this->pdo->prepare("INSERT INTO users (role_id, full_name, email, phone, password_hash, status) VALUES (?, ?, ?, '0911000222', 'hash', 'active')");
        $ins->execute([$roleId, "Test {$prefix}", $email]);
        return (int) $this->pdo->lastInsertId();
    }

    public function test01LocationsAndPublicRecommendationsFallback(): void
    {
        $locations = $this->discovery->getLocations();
        $this->assertArrayHasKey('items', $locations);
        $this->assertNotEmpty($locations['items']);
        $this->assertArrayHasKey('district', $locations['items'][0]);
        $this->assertArrayHasKey('room_count', $locations['items'][0]);

        $recs = $this->discovery->getPublicRecommendations(['limit' => 4, 'district' => $locations['items'][0]['district']]);
        $this->assertArrayHasKey('items', $recs);
        $this->assertNotEmpty($recs['items']);
        $this->assertLessThanOrEqual(4, count($recs['items']));
        $this->assertArrayHasKey('recommendation_reasons', $recs['items'][0]);
    }

    public function test02CustomerFavoritesLifecycleAndCompareValidation(): void
    {
        $customerId = $this->createFreshCustomer('fav');
        $activeRooms = $this->pdo->query("SELECT r.room_id FROM rooms r JOIN studios s USING(studio_id) WHERE r.status = 'active' AND s.status = 'active' ORDER BY r.room_id LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertGreaterThanOrEqual(2, count($activeRooms));
        $room1 = (int) $activeRooms[0];
        $room2 = (int) $activeRooms[1];

        // Add favorites
        $added = $this->discovery->addFavorite($customerId, $room1);
        $this->assertContains($room1, $added['room_ids']);
        $this->discovery->addFavorite($customerId, $room2);

        $listed = $this->discovery->listFavorites($customerId);
        $this->assertSame(2, $listed['total']);
        $this->assertContains($room1, $listed['room_ids']);
        $this->assertContains($room2, $listed['room_ids']);

        // Remove favorite
        $removed = $this->discovery->removeFavorite($customerId, $room1);
        $this->assertNotContains($room1, $removed['room_ids']);
        $this->assertContains($room2, $removed['room_ids']);

        // Compare rooms returns requested rooms & gracefully ignores unavailable ID 999999
        $cmp = $this->discovery->compareRooms("{$room1},{$room2},999999");
        $this->assertSame(2, $cmp['count']);
        $this->assertContains(999999, $cmp['unavailable_ids']);
        $this->assertArrayHasKey('policy', $cmp['items'][0]);
        $this->assertArrayHasKey('rates', $cmp['items'][0]);

        // Personalized endpoints work safely even before first booking
        $prev = $this->discovery->listPreviouslyBookedRooms($customerId, 4);
        $this->assertSame([], $prev['items']);
        $pers = $this->discovery->getPersonalizedRecommendations($customerId, 4);
        $this->assertNotEmpty($pers['items']);

        // Non-numeric / empty compare query rejected cleanly
        try {
            $this->discovery->compareRooms('');
            $this->fail('Empty compare ids must reject');
        } catch (ApiException $e) {
            $this->assertSame('invalid_compare_ids', $e->getErrorCode());
        }
    }
}
