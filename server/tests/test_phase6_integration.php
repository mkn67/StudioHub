<?php

declare(strict_types=1);

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/TestClockHelper.php';

if (class_exists(\Dotenv\Dotenv::class) && file_exists(dirname(__DIR__) . '/.env')) {
    \Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
}

use Tests\TestClockHelper;

/**
 * Phase 6 Integration Test Suite
 * Covers check-availability, booking creation, pricing, buffering, stock peak usage,
 * and scenarios T3, T4, T10, T11, T14, T18, T23, T25, T27.
 */

$baseUrl = getenv('API_BASE_URL') ?: 'http://localhost:80';
$passed = 0;
$failed = 0;

function makeRequest(string $method, string $path, ?array $body = null, ?string $token = null): array
{
    global $baseUrl;
    $url = $baseUrl . $path;
    $ch = curl_init($url);

    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = json_decode((string) $response, true) ?? [];
    return [
        'code' => $httpCode,
        'data' => $decoded,
        'raw'  => $response,
    ];
}

function assertTest(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$message}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$message}\n";
        $failed++;
    }
}

echo "=== STARTING PHASE 6 INTEGRATION TESTS ===\n\n";

$pdo = \App\Core\Db::getConnection();
$fixtures = TestClockHelper::resolveCatalogFixtures($pdo, true);

$roomA1 = $fixtures['room_a1'];
$roomA2 = $fixtures['room_a2'];
$roomA1Id = (int) $roomA1['room_id'];
$rateA1Id = (int) $roomA1['rate_id'];
$rateA1Price = (int) $roomA1['unit_price'];
$roomA2Id = (int) $roomA2['room_id'];
$rateA2Id = (int) $roomA2['rate_id'];
$crossStudioEq = $fixtures['cross_studio_eq'];
$crossRoomRate = $fixtures['cross_room_rate'];
$hourEquipA = $fixtures['hour_equip_a'];
$sessionEquipA = $fixtures['session_equip_a'];
$monthRateA = $fixtures['month_rate_a'];

assertTest(
    $crossStudioEq !== null && $crossRoomRate !== null && $hourEquipA !== null && $sessionEquipA !== null && $monthRateA !== null,
    'Resolved catalog fixtures from database dynamically'
);

// 1. Log in users
$resCustLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'customer@studio.local',
    'password' => 'password123',
]);
$customerToken = $resCustLogin['data']['data']['token'] ?? null;
assertTest($resCustLogin['code'] === 200 && $customerToken !== null, "Customer logged in successfully");

$resHostLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'host1@studio.local',
    'password' => 'password123',
]);
$hostToken = $resHostLogin['data']['data']['token'] ?? null;
assertTest($resHostLogin['code'] === 200 && $hostToken !== null, "Host logged in successfully");

// --- 2. Auth & Role enforcement ---
echo "\n--- 2. Auth & Role Enforcement ---\n";
// Unauthenticated POST /api/bookings -> 401
$resUnauth = makeRequest('POST', '/api/bookings', ['room_id' => $roomA1Id]);
assertTest($resUnauth['code'] === 401, "Unauthenticated POST /api/bookings returned 401");

// Host calling POST /api/bookings -> 403 (customer only)
$resHostBooking = makeRequest('POST', '/api/bookings', ['room_id' => $roomA1Id], $hostToken);
assertTest($resHostBooking['code'] === 403, "Host calling POST /api/bookings returned 403");

// Public check-availability without auth -> 200
$availDay1 = TestClockHelper::findFreeFutureDay($pdo, [$roomA1Id], 3, 9, 13);
$availDay2 = TestClockHelper::findFreeFutureDay($pdo, [$roomA1Id], 4, 9, 13);
$resPublicCheck = makeRequest('POST', '/api/bookings/check-availability', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$availDay1} 09:00:00",
    'end_time'   => "{$availDay1} 12:00:00",
]);
assertTest($resPublicCheck['code'] === 200, "POST /api/bookings/check-availability works publicly without auth (HTTP 200)");
$availabilityCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
$resPublicCheckAgain = makeRequest('POST', '/api/bookings/check-availability', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$availDay2} 09:00:00",
    'end_time'   => "{$availDay2} 11:00:00",
]);
$availabilityCountAfter = (int) $pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
assertTest(
    $resPublicCheckAgain['code'] === 200 && $availabilityCountAfter === $availabilityCountBefore,
    'T23: availability evaluation succeeds without adding a booking row'
);

// --- 3. T23: check-availability does not modify DB & enforces party_size ---
echo "\n--- 3. T23: check-availability ---\n";
$resOverCapacity = makeRequest('POST', '/api/bookings/check-availability', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$availDay1} 09:00:00",
    'end_time'   => "{$availDay1} 12:00:00",
    'party_size' => 9999,
]);
assertTest($resOverCapacity['code'] === 400, "check-availability with party_size > capacity returned 400");
assertTest(($resOverCapacity['data']['errors'][0]['code'] ?? '') === 'capacity_exceeded', "Error code is capacity_exceeded");

// Invalid times
$resPastTime = makeRequest('POST', '/api/bookings/check-availability', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => '2020-01-01 09:00:00',
    'end_time'   => '2020-01-01 12:00:00',
]);
assertTest($resPastTime['code'] === 400, "start_time in past returned 400");

$resReversedTime = makeRequest('POST', '/api/bookings/check-availability', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$availDay1} 12:00:00",
    'end_time'   => "{$availDay1} 09:00:00",
]);
assertTest($resReversedTime['code'] === 400, "end_time before start_time returned 400");

// --- 4. T10 & T11: Cross studio equipment & Invalid rate ---
echo "\n--- 4. T10 & T11: Cross studio equipment & Invalid rate ---\n";
$resCrossStudioEq = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$availDay1} 09:00:00",
    'end_time'   => "{$availDay1} 11:00:00",
    'equipments' => [['equipment_id' => (int) $crossStudioEq['equipment_id'], 'quantity' => 1]],
], $customerToken);
assertTest($resCrossStudioEq['code'] === 400, "T10: Equipment from different studio returned 400");
assertTest(
    ($resCrossStudioEq['data']['errors'][0]['code'] ?? '') === 'invalid_equipment',
    "T10: Error code is invalid_equipment"
);

$resWrongRate = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => (int) $crossRoomRate['rate_id'],
    'start_time' => "{$availDay1} 09:00:00",
    'end_time'   => "{$availDay1} 11:00:00",
], $customerToken);
assertTest($resWrongRate['code'] === 400, "T11: rate_id from different room returned 400");
assertTest(
    ($resWrongRate['data']['errors'][0]['code'] ?? '') === 'invalid_rate',
    "T11: Error code is invalid_rate"
);

// --- 5. Booking Creation, Codes, and T25 ---
echo "\n--- 5. Booking Creation & T25 ---\n";
$mainDay = TestClockHelper::findFreeFutureDay($pdo, [$roomA1Id, $roomA2Id], 6, 8, 22);
$mainDayCompact = str_replace('-', '', $mainDay);

$sessionEqId = (int) $sessionEquipA['equipment_id'];
$sessionEqPrice = (int) $sessionEquipA['unit_price'];
$sessionEqMult = $sessionEquipA['pricing_unit'] === 'hour' ? 3 : 1;
$expectedRoomAmt = $rateA1Price * 3;
$expectedEqAmt = $sessionEqPrice * 2 * $sessionEqMult;
$expectedTotal = $expectedRoomAmt + $expectedEqAmt;
$expectedDeposit = (int) round($expectedTotal * 0.30);

$resCreateBooking = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$mainDay} 11:00:00",
    'end_time'   => "{$mainDay} 14:00:00", // 3 hours
    'party_size' => min(5, (int) $roomA1['capacity']),
    'equipments' => [
        ['equipment_id' => $sessionEqId, 'quantity' => 2],
    ],
], $customerToken);

assertTest($resCreateBooking['code'] === 201, "Customer created booking successfully (HTTP 201)");
$bData = $resCreateBooking['data']['data'] ?? [];
$bookingCode = $bData['booking_code'] ?? '';
assertTest(str_starts_with($bookingCode, "BK-{$mainDayCompact}-"), "Booking code format is BK-{$mainDayCompact}-NNNN: {$bookingCode}");
assertTest(!str_contains($bookingCode, 'TMP-'), "No TMP- prefix remains in final booking code");
assertTest(($bData['status'] ?? '') === 'pending', "Booking status is 'pending'");
assertTest(!empty($bData['expires_at']), "T25: pending booking has expires_at set (" . ($bData['expires_at'] ?? '') . ")");
assertTest((int) ($bData['total_amount'] ?? -1) === $expectedTotal, "Total amount is {$expectedTotal} VND");
assertTest((int) ($bData['deposit_amount'] ?? -1) === $expectedDeposit, "Deposit amount (30%) is {$expectedDeposit} VND");

// T25: a pending hold whose expires_at has passed no longer blocks availability.
$staleDay = TestClockHelper::findFreeFutureDay($pdo, [$roomA1Id], 10, 8, 13);
$expireHold = $pdo->prepare(
    "UPDATE bookings SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE booking_id = ?"
);
$resStaleHold = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$staleDay} 09:00:00",
    'end_time'   => "{$staleDay} 12:00:00",
], $customerToken);
$staleBookingId = (int) ($resStaleHold['data']['data']['booking_id'] ?? 0);
$expireHold->execute([$staleBookingId]);
$resExpiredHoldAvailability = makeRequest('POST', '/api/bookings/check-availability', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$staleDay} 09:00:00",
    'end_time'   => "{$staleDay} 12:00:00",
]);
assertTest(
    $resStaleHold['code'] === 201 && $resExpiredHoldAvailability['code'] === 200,
    'T25: pending booking past expires_at no longer blocks check-availability'
);

// --- 6. T3 & T4: Schedule Overlap & Buffer (Section 5.1) ---
echo "\n--- 6. T3 & T4: Buffer & Overlap Rules ---\n";
// Booking A occupies Room 1: 11:00 to 14:00 (busy until 14:30 due to 30m buffer)

// T3a: Booking at 14:15 to 16:15 (busy_start 14:15 < busy_end 14:30) -> 409 room_occupied
$resOverlap1415 = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$mainDay} 14:15:00",
    'end_time'   => "{$mainDay} 16:15:00",
], $customerToken);
assertTest($resOverlap1415['code'] === 409, "T3a: Booking starting at 14:15 rejected with 409 room_occupied");
assertTest(($resOverlap1415['data']['errors'][0]['code'] ?? '') === 'room_occupied', "Error code is room_occupied");

// T3b: Booking at 14:30 to 16:30 (busy_start 14:30 >= busy_end 14:30) -> 201 Created
$resAdjacent1430 = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$mainDay} 14:30:00",
    'end_time'   => "{$mainDay} 16:30:00",
], $customerToken);
assertTest($resAdjacent1430['code'] === 201, "T3b: Booking starting at 14:30 accepted with 201 Created");

// T4: Booking from 08:30 to 10:30 (within studio hours >= 08:00, 2h >= min_units, busy_end = 11:00 exact match) -> 201 Created
$resBefore1030 = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$mainDay} 08:30:00",
    'end_time'   => "{$mainDay} 10:30:00",
], $customerToken);
assertTest($resBefore1030['code'] === 201, "T4: Booking ending at 10:30 (busy_end 11:00) before 11:00 accepted with 201 Created");

// --- 7. T14: Stock Peak Usage Scenarios ---
echo "\n--- 7. T14: Stock Peak Usage Scenarios ---\n";
$stockDay = TestClockHelper::findFreeFutureDay($pdo, [$roomA1Id, $roomA2Id], 14, 8, 22);
$stockEqId = (int) $hourEquipA['equipment_id'];
$stockTotal = (int) $hourEquipA['total_quantity'];
$halfQty = intdiv($stockTotal, 2);
$overQty = $stockTotal - $halfQty + 1;

// Step 1: Booking A in Room A1: 08:30 to 10:30 (2h, qty = half) -> 201
$resStockA = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$stockDay} 08:30:00",
    'end_time'   => "{$stockDay} 10:30:00",
    'equipments' => [['equipment_id' => $stockEqId, 'quantity' => $halfQty]],
], $customerToken);
assertTest($resStockA['code'] === 201, "T14: Booking A in Room {$roomA1Id} (08:30-10:30, {$halfQty} units) created");

// Step 2: Booking B in Room A1: 11:00 to 13:00 (2h, adjacent after 10:30 + 30m, qty = half) -> 201
$resStockB = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA1Id,
    'rate_id'    => $rateA1Id,
    'start_time' => "{$stockDay} 11:00:00",
    'end_time'   => "{$stockDay} 13:00:00",
    'equipments' => [['equipment_id' => $stockEqId, 'quantity' => $halfQty]],
], $customerToken);
assertTest($resStockB['code'] === 201, "T14: Booking B in Room {$roomA1Id} (11:00-13:00, {$halfQty} units) created");

// Step 3: Booking in Room A2 (same studio): 09:30 to 11:30 requesting $halfQty units
// Peak simultaneous usage on Room A1 is $halfQty; $halfQty + $halfQty <= $stockTotal -> 201
$resStockNew2 = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA2Id,
    'rate_id'    => $rateA2Id,
    'start_time' => "{$stockDay} 09:30:00",
    'end_time'   => "{$stockDay} 11:30:00",
    'equipments' => [['equipment_id' => $stockEqId, 'quantity' => $halfQty]],
], $customerToken);
assertTest($resStockNew2['code'] === 201, "T14: New booking in Room {$roomA2Id} requesting {$halfQty} units accepted with 201");

// Step 4: Variant: Another booking in Room A2 (12:00-14:00, overlaps Booking B) requesting $overQty units
// Peak $halfQty + $overQty > $stockTotal -> 409 equipment_insufficient
$resStockNew3 = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA2Id,
    'rate_id'    => $rateA2Id,
    'start_time' => "{$stockDay} 12:00:00",
    'end_time'   => "{$stockDay} 14:00:00",
    'equipments' => [['equipment_id' => $stockEqId, 'quantity' => $overQty]],
], $customerToken);
assertTest($resStockNew3['code'] === 409, "T14 Variant: Over peak capacity rejected with 409 equipment_insufficient");
assertTest(($resStockNew3['data']['errors'][0]['code'] ?? '') === 'equipment_insufficient', "T14 Variant: Error code is equipment_insufficient");

// --- 8. T18: Long Term Booking Calculation ---
echo "\n--- 8. T18: Long Term Booking Calculation ---\n";
$monthRoomId = (int) $monthRateA['room_id'];
$monthRateId = (int) $monthRateA['rate_id'];
$monthUnitPrice = (int) $monthRateA['unit_price'];
$t18StartDay = TestClockHelper::findFreeFutureRange($pdo, [$monthRoomId], 47, 25);
$t18EndDay = (new DateTimeImmutable($t18StartDay, TestClockHelper::timezone()))->modify('+45 days')->format('Y-m-d');
$t18HourMult = $hourEquipA['pricing_unit'] === 'hour' ? 1080 : 1;
$t18ExpectedRoom = $monthUnitPrice * 2;
$t18ExpectedEq = (int) $hourEquipA['unit_price'] * $t18HourMult;
$t18ExpectedTotal = $t18ExpectedRoom + $t18ExpectedEq;
$t18ExpectedDeposit = (int) round($t18ExpectedTotal * 0.30);

$resT18 = makeRequest('POST', '/api/bookings', [
    'room_id'    => $monthRoomId,
    'rate_id'    => $monthRateId,
    'start_time' => "{$t18StartDay} 09:00:00",
    'end_time'   => "{$t18EndDay} 09:00:00",
    'equipments' => [['equipment_id' => $stockEqId, 'quantity' => 1]],
], $customerToken);

assertTest($resT18['code'] === 201, "T18: Long term booking created with 201");
$t18Data = $resT18['data']['data'] ?? [];
assertTest(($t18Data['booking_type'] ?? '') === 'long_term', "T18: booking_type is 'long_term'");
assertTest((float) ($t18Data['rental_units'] ?? 0) === 2.0, "T18: rental_units is ceil(45/30) = 2.0");
assertTest((int) ($t18Data['room_amount'] ?? -1) === $t18ExpectedRoom, "T18: room_amount is {$t18ExpectedRoom} VND");
assertTest((int) ($t18Data['equipment_amount'] ?? -1) === $t18ExpectedEq, "T18: equipment_amount is {$t18ExpectedEq} VND");
assertTest((int) ($t18Data['total_amount'] ?? -1) === $t18ExpectedTotal, "T18: total_amount is {$t18ExpectedTotal} VND");
assertTest((int) ($t18Data['deposit_amount'] ?? -1) === $t18ExpectedDeposit, "T18: deposit_amount is {$t18ExpectedDeposit} VND");

// --- 9. T27: Rate Validity Locked at DATE(start_time) ---
echo "\n--- 9. T27: Rate Validity at DATE(start_time) ---\n";
$promoBaseDay = TestClockHelper::findFreeFutureRange($pdo, [$roomA2Id], 8, 90);
$promoFrom = TestClockHelper::futureDate(0);
$promoTo = (new DateTimeImmutable($promoBaseDay, TestClockHelper::timezone()))->modify('+3 days')->format('Y-m-d');
$promoValidDay = (new DateTimeImmutable($promoBaseDay, TestClockHelper::timezone()))->modify('+2 days')->format('Y-m-d');
$promoExpiredDay = (new DateTimeImmutable($promoBaseDay, TestClockHelper::timezone()))->modify('+4 days')->format('Y-m-d');

$resCreatePromo = makeRequest('POST', "/api/rooms/{$roomA2Id}/rates", [
    'rate_unit'      => 'hour',
    'unit_price'     => 250000,
    'minimum_units'  => 1,
    'effective_from' => $promoFrom,
    'effective_to'   => $promoTo,
], $hostToken);
assertTest($resCreatePromo['code'] === 201, "Host created promotional rate effective until {$promoTo}");
$promoRateId = $resCreatePromo['data']['data']['rate_id'] ?? null;

$resPromoValid = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA2Id,
    'rate_id'    => $promoRateId,
    'start_time' => "{$promoValidDay} 09:00:00",
    'end_time'   => "{$promoValidDay} 12:00:00",
], $customerToken);
assertTest($resPromoValid['code'] === 201, "T27: Booking starting on {$promoValidDay} accepted with 201");
$promoBookingId = (int) ($resPromoValid['data']['data']['booking_id'] ?? 0);
$promoSnapshot = $resPromoValid['data']['data'] ?? [];

$resPromoUpdate = makeRequest('PATCH', "/api/rooms/{$roomA2Id}/rates/{$promoRateId}", [
    'unit_price' => 300000,
    'status'     => 'inactive',
], $hostToken);
$resPromoBookingDetail = makeRequest('GET', "/api/bookings/{$promoBookingId}", null, $customerToken);
$promoDetail = $resPromoBookingDetail['data']['data'] ?? [];
assertTest($resPromoUpdate['code'] === 200, "T27: Host changed and deactivated the rate after booking");
assertTest(
    $resPromoBookingDetail['code'] === 200
        && (int) ($promoDetail['room_unit_price'] ?? -1) === (int) ($promoSnapshot['room_unit_price'] ?? -2)
        && (int) ($promoDetail['total_amount'] ?? -1) === (int) ($promoSnapshot['total_amount'] ?? -2),
    'T27: Existing booking retains its original rate and total amount snapshot'
);

$resPromoExpired = makeRequest('POST', '/api/bookings', [
    'room_id'    => $roomA2Id,
    'rate_id'    => $promoRateId,
    'start_time' => "{$promoExpiredDay} 09:00:00",
    'end_time'   => "{$promoExpiredDay} 12:00:00",
], $customerToken);
assertTest($resPromoExpired['code'] === 400, "T27: Booking starting on {$promoExpiredDay} rejected with 400 (rate expired)");

echo "\n============================================\n";
echo "PHASE 6 TEST SUMMARY: {$passed} / " . ($passed + $failed) . " tests passed.\n";
if ($failed === 0) {
    echo ">>> PHASE 6 FUNCTIONAL TESTS PASSED 100% <<<\n";
    exit(0);
}

echo ">>> PHASE 6 TESTS FAILED WITH {$failed} FAILURES <<<\n";
exit(1);
