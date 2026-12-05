#!/usr/bin/env python3
"""
Phase 1 Real Parallel Concurrency Test Suite.
Fires concurrent HTTP requests via threading.Barrier against the live API + MySQL 8.0.
"""

import json
import random
import sys
import threading
import urllib.error
import urllib.request
import uuid

BASE_URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8000"


def request_json(method, path, body=None, token=None, headers=None):
    url = f"{BASE_URL}{path}"
    req_headers = {"Content-Type": "application/json"}
    if token:
        req_headers["Authorization"] = f"Bearer {token}"
    if headers:
        req_headers.update(headers)
    data = json.dumps(body).encode("utf-8") if body is not None else None
    req = urllib.request.Request(url, data=data, headers=req_headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            return {"code": resp.getcode(), "body": json.loads(resp.read().decode("utf-8"))}
    except urllib.error.HTTPError as err:
        raw = err.read().decode("utf-8")
        try:
            parsed = json.loads(raw)
        except Exception:
            parsed = {"raw": raw}
        return {"code": err.code, "body": parsed}


def login(email, password):
    res = request_json("POST", "/api/auth/login", {"email": email, "password": password})
    assert res["code"] == 200, f"Login failed for {email}: {res}"
    return res["body"]["data"]["token"]


def register_fresh_customer(idx, run_tag):
    email = f"conc_{run_tag}_{idx}@studio.local"
    reg = request_json("POST", "/api/auth/register", {
        "full_name": f"Khach Dong Thoi {idx}",
        "email": email,
        "password": "password123",
        "phone": f"0911{random.randint(100000, 999999)}",
    })
    assert reg["code"] == 201, f"Register failed for {email}: {reg}"
    return reg["body"]["data"]["token"]


def test_5_concurrent_customers_same_slot(tokens, year_base):
    print("\n--- T1: 5 Concurrent Customers Booking Same Room & Time ---")
    barrier = threading.Barrier(len(tokens))
    results = [None] * len(tokens)
    payload = {
        "room_id": 1,
        "rate_id": 1,
        "start_time": f"{year_base}-05-10 09:00:00",
        "end_time": f"{year_base}-05-10 11:00:00",
        "party_size": 2,
    }

    def worker(i):
        barrier.wait()
        results[i] = request_json("POST", "/api/bookings", payload, tokens[i])

    threads = [threading.Thread(target=worker, args=(i,)) for i in range(len(tokens))]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

    codes = [r["code"] for r in results]
    print(f"  Codes: {codes}")
    ok = codes.count(201) == 1 and codes.count(409) == len(tokens) - 1
    assert ok, f"Expected 1x201 and 4x409, got {results}"
    print("  [PASS] Exactly 1 booking created, 4 rejected with 409")


def test_concurrent_partial_overlap_and_adjacent(tokens, year_base):
    print("\n--- T2: Concurrent Partial Overlap vs Adjacent ---")
    barrier = threading.Barrier(2)
    res_overlap = [None, None]
    p1 = {"room_id": 1, "rate_id": 1, "start_time": f"{year_base}-05-11 09:00:00", "end_time": f"{year_base}-05-11 11:00:00"}
    p2 = {"room_id": 1, "rate_id": 1, "start_time": f"{year_base}-05-11 10:00:00", "end_time": f"{year_base}-05-11 12:00:00"}

    def w(i, payload):
        barrier.wait()
        res_overlap[i] = request_json("POST", "/api/bookings", payload, tokens[i])

    t1 = threading.Thread(target=w, args=(0, p1))
    t2 = threading.Thread(target=w, args=(1, p2))
    t1.start(); t2.start(); t1.join(); t2.join()
    codes = [r["code"] for r in res_overlap]
    print(f"  Partial overlap codes: {codes}")
    assert codes.count(201) == 1 and codes.count(409) == 1, f"Overlap failed: {res_overlap}"

    # Adjacent: [09:00, 11:00] (busy_end 11:30) and [11:30, 13:30]
    barrier2 = threading.Barrier(2)
    res_adj = [None, None]
    a1 = {"room_id": 1, "rate_id": 1, "start_time": f"{year_base}-05-12 09:00:00", "end_time": f"{year_base}-05-12 11:00:00"}
    a2 = {"room_id": 1, "rate_id": 1, "start_time": f"{year_base}-05-12 11:30:00", "end_time": f"{year_base}-05-12 13:30:00"}

    def w2(i, payload):
        barrier2.wait()
        res_adj[i] = request_json("POST", "/api/bookings", payload, tokens[i])

    t3 = threading.Thread(target=w2, args=(0, a1))
    t4 = threading.Thread(target=w2, args=(1, a2))
    t3.start(); t4.start(); t3.join(); t4.join()
    adj_codes = [r["code"] for r in res_adj]
    print(f"  Adjacent codes: {adj_codes}")
    assert adj_codes == [201, 201], f"Adjacent bookings should both succeed: {res_adj}"
    print("  [PASS] Partial overlap blocked & adjacent bookings both succeeded")


def test_concurrent_duplicate_callbacks_and_refunds(cust_token, host_token, year_base):
    print("\n--- T3: 5 Concurrent Duplicate Payment Callbacks & Refund Idempotency ---")
    bk = request_json("POST", "/api/bookings", {
        "room_id": 1,
        "rate_id": 1,
        "start_time": f"{year_base}-05-13 09:00:00",
        "end_time": f"{year_base}-05-13 11:00:00",
    }, cust_token)
    assert bk["code"] == 201, bk
    booking_id = bk["body"]["data"]["booking_id"]

    pend = request_json("POST", f"/api/bookings/{booking_id}/payments", {
        "payment_type": "full",
        "simulate_outcome": "pending",
    }, cust_token, {"Idempotency-Key": f"pend-{uuid.uuid4()}"})
    assert pend["code"] == 201, pend
    tx_code = pend["body"]["data"]["transaction_code"]
    amount = pend["body"]["data"]["amount"]

    summary_before = request_json("GET", "/api/host/finance/summary", token=host_token)["body"]["data"]

    event_id = f"evt-conc-{uuid.uuid4()}"
    n = 5
    barrier = threading.Barrier(n)
    cb_results = [None] * n

    def cb_worker(i):
        barrier.wait()
        cb_results[i] = request_json("POST", "/api/payments/sandbox/callback", {
            "event_id": event_id,
            "transaction_code": tx_code,
            "outcome": "success",
        })

    threads = [threading.Thread(target=cb_worker, args=(i,)) for i in range(n)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

    assert all(r["code"] == 200 for r in cb_results), f"Callback errors: {cb_results}"
    summary_after_cb = request_json("GET", "/api/host/finance/summary", token=host_token)["body"]["data"]
    assert summary_after_cb["pending_balance"] == summary_before["pending_balance"] + amount, (
        f"Host pending credited wrong delta: before={summary_before}, after={summary_after_cb}"
    )
    assert summary_after_cb["reconciled"] is True

    # Confirm booking then test 5 concurrent duplicate refund requests with same Idempotency-Key
    conf = request_json("PATCH", f"/api/bookings/{booking_id}/status", {"status": "confirmed"}, host_token)
    assert conf["code"] == 200, conf

    refund_key = f"ref-conc-{uuid.uuid4()}"
    barrier_ref = threading.Barrier(n)
    ref_results = [None] * n

    def ref_worker(i):
        barrier_ref.wait()
        ref_results[i] = request_json("POST", f"/api/bookings/{booking_id}/refunds", {
            "amount": 50000,
            "reason": "concurrent_dup_test",
        }, host_token, {"Idempotency-Key": refund_key})

    ref_threads = [threading.Thread(target=ref_worker, args=(i,)) for i in range(n)]
    for t in ref_threads:
        t.start()
    for t in ref_threads:
        t.join()

    ref_codes = [r["code"] for r in ref_results]
    print(f"  Duplicate refund HTTP codes: {ref_codes}")
    assert all(c in (200, 201) for c in ref_codes), ref_results

    summary_after_ref = request_json("GET", "/api/host/finance/summary", token=host_token)["body"]["data"]
    assert summary_after_ref["pending_balance"] == summary_after_cb["pending_balance"] - 50000
    assert summary_after_ref["total_refunded"] == summary_after_cb["total_refunded"] + 50000
    assert summary_after_ref["reconciled"] is True

    # Two concurrent full-remaining refunds with DIFFERENT keys: exactly 1 succeeds, 1 gets 409 already_refunded
    barrier_race = threading.Barrier(2)
    race_results = [None, None]

    def race_worker(i):
        barrier_race.wait()
        race_results[i] = request_json("POST", f"/api/bookings/{booking_id}/refunds", {
            "reason": "race_full_remaining",
        }, host_token, {"Idempotency-Key": f"race-{i}-{uuid.uuid4()}"})

    rt1 = threading.Thread(target=race_worker, args=(0,))
    rt2 = threading.Thread(target=race_worker, args=(1,))
    rt1.start(); rt2.start(); rt1.join(); rt2.join()
    race_codes = [r["code"] for r in race_results]
    print(f"  Competing full-refund codes: {race_codes}")
    assert race_codes.count(201) == 1 and race_codes.count(409) == 1, race_results
    print("  [PASS] Duplicate callbacks and concurrent refunds handled atomically & reconciled")


def main():
    print(f"=== PHASE 1 PARALLEL CONCURRENCY TESTS ({BASE_URL}) ===")
    run_tag = uuid.uuid4().hex[:8]
    year_base = random.randint(2031, 2090)
    tokens = [register_fresh_customer(i, run_tag) for i in range(1, 6)]
    host_token = login("host1@studio.local", "password123")
    test_5_concurrent_customers_same_slot(tokens, year_base)
    test_concurrent_partial_overlap_and_adjacent(tokens, year_base)
    test_concurrent_duplicate_callbacks_and_refunds(tokens[0], host_token, year_base)
    print("\n>>> ALL PHASE 1 PARALLEL CONCURRENCY TESTS PASSED <<<")


if __name__ == "__main__":
    main()
