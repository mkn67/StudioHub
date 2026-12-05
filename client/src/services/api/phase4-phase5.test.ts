import assert from "node:assert/strict";
import test from "node:test";
import { validateHelpdeskResponse } from "@/features/helpdesk/services/phpHelpdeskAdapter";
import { formatComparisonDelta, reportingPreset } from "@/features/host/host-presentation";

test("reportingPreset computes Vietnam date ranges and formatComparisonDelta handles null cleanly", () => {
  assert.deepEqual(reportingPreset("today", "2026-12-05"), { from: "2026-12-05", to: "2026-12-06" });
  assert.deepEqual(reportingPreset("7", "2026-12-05"), { from: "2026-11-29", to: "2026-12-06" });
  assert.deepEqual(reportingPreset("month", "2026-12-05"), { from: "2026-12-01", to: "2027-01-01" });
  assert.deepEqual(reportingPreset("last_month", "2026-12-05"), { from: "2026-11-01", to: "2026-12-01" });
  assert.equal(formatComparisonDelta(null), "Chưa có kỳ trước để đối chiếu");
  assert.equal(formatComparisonDelta(12.5), "+12.5% so với kỳ trước");
  assert.equal(formatComparisonDelta(-4.2), "-4.2% so với kỳ trước");
});

test("validateHelpdeskResponse accepts rich room and booking_draft cards and rejects tampered deep links", () => {
  const draftId = "ab".repeat(24);
  const valid = validateHelpdeskResponse({
    text: "Bản nháp đã sẵn sàng",
    mode: "connected",
    state: "answered",
    sources: [],
    cards: [
      {
        kind: "room",
        title: "Phòng Podcast A",
        roomId: "12",
        description: "Sức chứa 4 người",
        studioName: "Apex Studio",
        district: "Quận 1",
        capacity: 4,
        hourlyPrice: 250000,
        rateUnit: "hour",
        imageUrl: "/uploads/room12.jpg",
      },
      {
        kind: "booking_draft",
        title: "Bản nháp đặt phòng: Phòng Podcast A",
        draftId,
        roomId: 12,
        roomName: "Phòng Podcast A",
        startTime: "2099-11-15 09:00:00",
        endTime: "2099-11-15 11:00:00",
        partySize: 4,
        estimatedTotal: 500000,
        depositAmount: 150000,
        benefitLabel: "Ưu đãi hạng thành viên",
        deepLink: `/rooms/12/book?draftId=${draftId}`,
        expiresAt: "2099-11-15 08:00:00",
        availabilityNotice: "Chưa giữ lịch phòng.",
      },
    ],
  });

  assert.equal(valid.cards?.length, 2);
  assert.equal(valid.cards?.[0]?.kind, "room");
  assert.equal(valid.cards?.[1]?.kind, "booking_draft");
  if (valid.cards?.[1]?.kind === "booking_draft") {
    assert.equal(valid.cards[1].roomId, "12");
    assert.equal(valid.cards[1].deepLink, `/rooms/12/book?draftId=${draftId}`);
  }

  assert.throws(() =>
    validateHelpdeskResponse({
      text: "Invalid link",
      mode: "connected",
      state: "answered",
      sources: [],
      cards: [
        {
          kind: "booking_draft",
          title: "Bad Draft",
          draftId,
          roomId: 12,
          roomName: "Phòng Podcast A",
          startTime: "2099-11-15 09:00:00",
          endTime: "2099-11-15 11:00:00",
          partySize: 4,
          estimatedTotal: 500000,
          depositAmount: 150000,
          deepLink: "https://evil.test/steal",
          expiresAt: "2099-11-15 08:00:00",
          availabilityNotice: "Notice",
        },
      ],
    })
  );
});
