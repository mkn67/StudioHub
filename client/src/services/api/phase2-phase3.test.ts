import assert from "node:assert/strict";
import test from "node:test";
import { stepInvertedFilterValue } from "@/features/marketplace/FilterNumberStepper";
import { MAX_COMPARE_ROOMS, normalizeCompareIds, toggleCompareId } from "@/features/marketplace/CustomerDiscoveryContext";
import { loyaltyTransactionLabels, paymentStatusLabels } from "./contracts";

test("inverted /rooms stepper increases on Down and decreases on Up with bounds clamping", () => {
  assert.equal(stepInvertedFilterValue(0, "down", 0, 10000, 5), 5);
  assert.equal(stepInvertedFilterValue(15, "down", 0, 10000, 5), 20);
  assert.equal(stepInvertedFilterValue(15, "up", 0, 10000, 5), 10);
  assert.equal(stepInvertedFilterValue(2, "up", 0, 10000, 5), 0);
  assert.equal(stepInvertedFilterValue(998, "down", 0, 1000, 5), 1000);
});

test("compare room helpers enforce dedupe, positive integer IDs, and max 4 rooms", () => {
  assert.deepEqual(normalizeCompareIds([1, 2, 2, "3", -1, 0, 4, 5]), [1, 2, 3, 4]);
  let list: number[] = [];
  for (const id of [10, 20, 30, 40, 50]) {
    list = toggleCompareId(list, id);
  }
  assert.equal(list.length, MAX_COMPARE_ROOMS);
  assert.deepEqual(list, [10, 20, 30, 40]);
  list = toggleCompareId(list, 20);
  assert.deepEqual(list, [10, 30, 40]);
});

test("contracts expose deposit_paid canonical label and voucher-free loyalty labels", () => {
  assert.equal(paymentStatusLabels.deposit_paid, "Đã cọc");
  assert.equal(paymentStatusLabels.partially_refunded, "Đã hoàn một phần");
  assert.ok("EARN" in loyaltyTransactionLabels);
  assert.ok("REFUND_ADJUSTMENT" in loyaltyTransactionLabels);
});
