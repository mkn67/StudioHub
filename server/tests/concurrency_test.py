#!/usr/bin/env python3
"""
Phase 6 Concurrency Test Suite (T1, T2, T15, T16)
Uses threading.Barrier to fire concurrent HTTP requests simultaneously against
dynamically discovered catalog fixtures and Asia/Ho_Chi_Minh future windows.
"""

from datetime import datetime, timedelta, timezone
import json
import re
import sys
import threading
import urllib.error
import urllib.parse
import urllib.request

BASE_URL = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8000"
HCM_TZ = timezone(timedelta(hours=7))


def api_get(path):
    url = f"{BASE_URL}{path}"
    req = urllib.request.Request(url, headers={"Accept": "application/json"})
    with urllib.request.urlopen(req) as resp:
        return json.loads(resp.read().decode("utf-8"))


def login(email, password):
    url = f"{BASE_URL}/api/auth/login"
    payload = json.dumps({"email": email, "password": password}).encode("utf-8")
    req = urllib.request.Request(
        url, data=payload, headers={"Content-Type": "application/json"}
    )
    with urllib.request.urlopen(req) as resp:
        data = json.loads(resp.read().decode("utf-8"))
        return data["data"]["token"]


def extract_items(envelope):
    data = envelope.get("data")
    if isinstance(data, list):
        return data
    if isinstance(data, dict):
        for key in ("items", "equipments", "rates", "bookings"):
            if isinstance(data.get(key), list):
                return data[key]
    return []


def discover_catalog():
    rooms_res = api_get("/api/rooms?limit=50")
    rooms = extract_items(rooms_res)
    enriched = []
    by_studio = {}

    for room in rooms:
        if room.get("status", "active") != "active":
            continue
        room_id = int(room["room_id"])
        studio_id = int(room["studio_id"])
        rates = extract_items(api_get(f"/api/rooms/{room_id}/rates"))
        hour_rate = next(
            (
                r
                for r in rates
                if r.get("status", "active") == "active"
                and r.get("rate_unit") == "hour"
                and int(r.get("minimum_units") or 1) <= 2
                and (r.get("maximum_units") is None or int(r["maximum_units"]) >= 3)
            ),
            None,
        )
        if not hour_rate:
            continue
        entry = {
            "room_id": room_id,
            "studio_id": studio_id,
            "rate_id": int(hour_rate["rate_id"]),
        }
        enriched.append(entry)
        by_studio.setdefault(studio_id, []).append(entry)

    if not enriched:
        raise RuntimeError("No active hourly rooms found in catalog")

    shared_eq_pair = None
    for studio_id, studio_rooms in by_studio.items():
        if len(studio_rooms) < 2:
            continue
        eqs = extract_items(api_get(f"/api/equipments?studio_id={studio_id}"))
        target_eq = next(
            (
                eq
                for eq in eqs
                if eq.get("status", "active") == "active"
                and int(eq.get("total_quantity") or 0) >= 2
            ),
            None,
        )
        if target_eq:
            shared_eq_pair = (studio_rooms[0], studio_rooms[1], target_eq)
            break

    if not shared_eq_pair:
        raise RuntimeError(
            "Could not find a studio with >=2 hourly rooms and active equipment (total_quantity >= 2)"
        )

    return {
        "rooms": enriched,
        "shared_eq_pair": shared_eq_pair,
    }


def is_window_free(room_id, start_str, end_str):
    day = start_str[:10]
    from_q = urllib.parse.quote(day)
    to_q = urllib.parse.quote(day)
    cal_res = api_get(f"/api/rooms/{room_id}/calendar?from={from_q}&to={to_q}")
    cal_data = cal_res.get("data")
    busy_slots = cal_data if isinstance(cal_data, list) else (cal_data.get("busy_slots") or cal_data.get("items") or []) if isinstance(cal_data, dict) else []

    fmt = "%Y-%m-%d %H:%M:%S"
    req_start = datetime.strptime(start_str, fmt)
    req_end_buf = datetime.strptime(end_str, fmt) + timedelta(minutes=30)

    for slot in busy_slots:
        s_raw = slot.get("busy_start") or slot.get("start_time") or slot.get("start")
        e_raw = slot.get("busy_end") or slot.get("busy_until") or slot.get("end_time") or slot.get("end")
        if not s_raw or not e_raw:
            continue
        s_dt = datetime.strptime(s_raw[:19], fmt)
        e_dt = datetime.strptime(e_raw[:19], fmt)
        if "busy_end" not in slot and "busy_until" not in slot:
            e_dt = e_dt + timedelta(minutes=30)
        if s_dt < req_end_buf and e_dt > req_start:
            return False
    return True


def find_free_day(room_ids, min_days_ahead=300, start_hour=9, end_hour=12):
    base = datetime.now(HCM_TZ) + timedelta(days=min_days_ahead)
    for offset in range(365):
        day = (base + timedelta(days=offset)).strftime("%Y-%m-%d")
        s_str = f"{day} {start_hour:02d}:00:00"
        e_str = f"{day} {end_hour:02d}:00:00"
        if all(is_window_free(rid, s_str, e_str) for rid in room_ids):
            return day
    raise RuntimeError("Could not find free future day for concurrency tests")


def send_booking_request(token, payload):
    url = f"{BASE_URL}/api/bookings"
    req_data = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(
        url,
        data=req_data,
        headers={
            "Content-Type": "application/json",
            "Authorization": f"Bearer {token}",
        },
    )
    try:
        with urllib.request.urlopen(req) as resp:
            code = resp.getcode()
            body = json.loads(resp.read().decode("utf-8"))
            return {"code": code, "body": body}
    except urllib.error.HTTPError as e:
        body = json.loads(e.read().decode("utf-8"))
        return {"code": e.code, "body": body}
    except Exception as e:
        return {"code": 500, "error": str(e)}


def send_payment_request(token, booking_id):
    url = f"{BASE_URL}/api/bookings/{booking_id}/payments"
    req_data = json.dumps({"payment_type": "deposit"}).encode("utf-8")
    req = urllib.request.Request(
        url,
        data=req_data,
        headers={
            "Content-Type": "application/json",
            "Authorization": f"Bearer {token}",
        },
    )
    try:
        with urllib.request.urlopen(req) as resp:
            return {"code": resp.getcode(), "body": json.loads(resp.read().decode("utf-8"))}
    except urllib.error.HTTPError as e:
        return {"code": e.code, "body": json.loads(e.read().decode("utf-8"))}
    except Exception as e:
        return {"code": 500, "error": str(e)}


def test_t1_concurrent_room_booking(token, primary_room):
    print("\n--- Testing T1: 2 Concurrent Booking Requests for Same Room & Time ---")
    day = find_free_day([primary_room["room_id"]], min_days_ahead=310, start_hour=9, end_hour=12)
    barrier = threading.Barrier(2)
    results = [None, None]

    payload = {
        "room_id": primary_room["room_id"],
        "rate_id": primary_room["rate_id"],
        "start_time": f"{day} 09:00:00",
        "end_time": f"{day} 12:00:00",
        "party_size": 2,
    }

    def worker(idx):
        barrier.wait()
        results[idx] = send_booking_request(token, payload)

    t1 = threading.Thread(target=worker, args=(0,))
    t2 = threading.Thread(target=worker, args=(1,))
    t1.start()
    t2.start()
    t1.join()
    t2.join()

    codes = [r["code"] for r in results]
    print(f"  Results: thread 0 -> {results[0]['code']}, thread 1 -> {results[1]['code']}")

    success_count = codes.count(201)
    conflict_count = codes.count(409)

    error_codes = []
    for r in results:
        if r["code"] == 409:
            errs = r.get("body", {}).get("errors", [])
            if errs:
                error_codes.append(errs[0].get("code"))

    ok = (
        success_count == 1
        and conflict_count == 1
        and ("room_occupied" in error_codes)
    )
    if ok:
        print("  [PASS] T1: Exactly 1 request succeeded (201), the other received 409 room_occupied")
        return True
    print(f"  [FAIL] T1: Expected [201, 409 room_occupied], got {codes} with error codes {error_codes}")
    return False


def test_t2_concurrent_equipment_stock(token, shared_eq_pair):
    room1, room2, eq = shared_eq_pair
    eq_id = int(eq["equipment_id"])
    eq_qty = int(eq["total_quantity"])
    print(f"\n--- Testing T2: 2 Concurrent Requests Competing for Stock = {eq_qty} (eq {eq_id}) Across Rooms {room1['room_id']} & {room2['room_id']} ---")

    day = find_free_day([room1["room_id"], room2["room_id"]], min_days_ahead=320, start_hour=9, end_hour=12)
    barrier = threading.Barrier(2)
    results = [None, None]

    payload1 = {
        "room_id": room1["room_id"],
        "rate_id": room1["rate_id"],
        "start_time": f"{day} 09:00:00",
        "end_time": f"{day} 12:00:00",
        "equipments": [{"equipment_id": eq_id, "quantity": eq_qty}],
    }
    payload2 = {
        "room_id": room2["room_id"],
        "rate_id": room2["rate_id"],
        "start_time": f"{day} 09:00:00",
        "end_time": f"{day} 12:00:00",
        "equipments": [{"equipment_id": eq_id, "quantity": eq_qty}],
    }

    def worker(idx, payload):
        barrier.wait()
        results[idx] = send_booking_request(token, payload)

    t1 = threading.Thread(target=worker, args=(0, payload1))
    t2 = threading.Thread(target=worker, args=(1, payload2))
    t1.start()
    t2.start()
    t1.join()
    t2.join()

    codes = [r["code"] for r in results]
    print(f"  Results: Room {room1['room_id']} -> {results[0]['code']}, Room {room2['room_id']} -> {results[1]['code']}")

    success_count = codes.count(201)
    conflict_count = codes.count(409)

    error_codes = []
    for r in results:
        if r["code"] == 409:
            errs = r.get("body", {}).get("errors", [])
            if errs:
                error_codes.append(errs[0].get("code"))

    ok = (
        success_count == 1
        and conflict_count == 1
        and ("equipment_insufficient" in error_codes)
    )
    if ok:
        print("  [PASS] T2: Exactly 1 request succeeded (201), the other received 409 equipment_insufficient")
        return True
    print(f"  [FAIL] T2: Expected [201, 409 equipment_insufficient], got {codes} with errors {error_codes}, results={results}")
    return False


def test_t15_concurrent_distinct_bookings(token, rooms):
    print("\n--- Testing T15: >= 10 Concurrent Booking Requests Across Different Slots/Rooms ---")
    n = 12
    pool = rooms[:4] if len(rooms) >= 4 else rooms
    barrier = threading.Barrier(n)
    results = [None] * n

    base_day_idx = 340
    payloads = []
    used_days = set()
    for i in range(n):
        room = pool[i % len(pool)]
        day = find_free_day([room["room_id"]], min_days_ahead=base_day_idx + i * 2, start_hour=9, end_hour=11)
        while (room["room_id"], day) in used_days:
            base_day_idx += 2
            day = find_free_day([room["room_id"]], min_days_ahead=base_day_idx + i * 2, start_hour=9, end_hour=11)
        used_days.add((room["room_id"], day))
        payloads.append({
            "room_id": room["room_id"],
            "rate_id": room["rate_id"],
            "start_time": f"{day} 09:00:00",
            "end_time": f"{day} 11:00:00",
            "party_size": 2,
        })

    def worker(idx):
        barrier.wait()
        results[idx] = send_booking_request(token, payloads[idx])

    threads = [threading.Thread(target=worker, args=(i,)) for i in range(n)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

    codes = [r["code"] for r in results]
    print(f"  Received status codes: {codes}")

    all_201 = all(c == 201 for c in codes)
    booking_codes = [
        r.get("body", {}).get("data", {}).get("booking_code", "")
        for r in results
    ]

    all_format_ok = all(
        re.match(r"^BK-\d{8}-\d{4}$", c) and not c.startswith("TMP-")
        for c in booking_codes
    )
    unique_codes = len(set(booking_codes)) == len(booking_codes)

    print(f"  Generated booking codes (first 4): {booking_codes[:4]} ...")

    if all_201 and all_format_ok and unique_codes:
        print(f"  [PASS] T15: All {n} concurrent requests succeeded (201), unique codes BK-YYYYMMDD-NNNN, no TMP-")
        return True
    print(f"  [FAIL] T15: all_201={all_201}, all_format_ok={all_format_ok}, unique_codes={unique_codes}")
    return False


def test_t16_concurrent_deposit(token, primary_room):
    print("\n--- Testing T16: Two Concurrent Deposit Payments for One Booking ---")
    day = find_free_day([primary_room["room_id"]], min_days_ahead=420, start_hour=9, end_hour=11)
    created = send_booking_request(token, {
        "room_id": primary_room["room_id"],
        "rate_id": primary_room["rate_id"],
        "start_time": f"{day} 09:00:00",
        "end_time": f"{day} 11:00:00",
    })
    booking_id = created.get("body", {}).get("data", {}).get("booking_id")
    if created.get("code") != 201 or not booking_id:
        print(f"  [FAIL] Could not create the payment test booking: {created}")
        return False

    barrier = threading.Barrier(2)
    results = [None, None]

    def worker(idx):
        barrier.wait()
        results[idx] = send_payment_request(token, booking_id)

    threads = [threading.Thread(target=worker, args=(i,)) for i in range(2)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()

    codes = [result["code"] for result in results]
    error_codes = []
    for result in results:
        errors = result.get("body", {}).get("errors", [])
        if result["code"] == 409 and errors:
            error_codes.append(errors[0].get("code"))
    detail_req = urllib.request.Request(
        f"{BASE_URL}/api/bookings/{booking_id}",
        headers={"Authorization": f"Bearer {token}"},
    )
    with urllib.request.urlopen(detail_req) as response:
        detail = json.loads(response.read().decode("utf-8"))
    payments = detail.get("data", {}).get("payments", [])
    ok = (
        codes.count(201) == 1
        and codes.count(409) == 1
        and "payment_duplicate" in error_codes
        and len(payments) == 1
        and payments[0].get("status") == "success"
    )
    if ok:
        print("  [PASS] T16: One payment succeeded, one returned 409 payment_duplicate, and one success payment is stored")
        return True
    print(f"  [FAIL] T16: codes={codes}, errors={error_codes}, stored_success_payments={len(payments)}")
    return False


def main():
    print("=== STARTING CONCURRENCY TESTS (T1, T2, T15, T16) ===")
    print(f"Target: {BASE_URL}")

    catalog = discover_catalog()
    primary_room = catalog["rooms"][0]
    token = login("customer@studio.local", "password123")
    print("  Customer logged in and catalog fixtures resolved via HTTP.")

    t1_ok = test_t1_concurrent_room_booking(token, primary_room)
    t2_ok = test_t2_concurrent_equipment_stock(token, catalog["shared_eq_pair"])
    t15_ok = test_t15_concurrent_distinct_bookings(token, catalog["rooms"])
    t16_ok = test_t16_concurrent_deposit(token, primary_room)

    print("\n==============================================")
    if t1_ok and t2_ok and t15_ok and t16_ok:
        print(">>> ALL CONCURRENCY TESTS PASSED 100% <<<")
        sys.exit(0)
    print(">>> CONCURRENCY TESTS FAILED <<<")
    sys.exit(1)


if __name__ == "__main__":
    main()
