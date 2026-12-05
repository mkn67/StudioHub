import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import { existsSync, mkdirSync } from "node:fs";
import path from "node:path";
import { chromium } from "playwright";

const APP_URL = process.env.E2E_APP_URL || "http://127.0.0.1:13000";
const DB_CONTAINER = process.env.E2E_DB_CONTAINER || "studiohub-p45-db";
const SCREENSHOT_DIR =
  process.env.E2E_SCREENSHOT_DIR ||
  "C:\\Users\\Admin\\.gemini\\antigravity\\brain\\07a6d24d-f133-46ae-986f-735ef8784eda\\screenshots";

function clearRateLimits() {
  execSync(
    `docker exec ${DB_CONTAINER} mysql -uroot -prootpass -e "DELETE FROM studio_backend_test.api_rate_limits;"`,
    { stdio: "ignore" }
  );
}

function clearPrior2099DraftTestRows() {
  execSync(
    `docker exec ${DB_CONTAINER} mysql -uroot -prootpass studio_backend_test -e "DELETE FROM booking_drafts WHERE start_time LIKE '2099-09-20%'; DELETE hft FROM host_financial_transactions hft JOIN bookings b ON b.booking_id = hft.booking_id WHERE b.start_time LIKE '2099-09-20%'; DELETE p FROM payments p JOIN bookings b ON b.booking_id = p.booking_id WHERE b.start_time LIKE '2099-09-20%'; DELETE bd FROM booking_details bd JOIN bookings b ON b.booking_id = bd.booking_id WHERE b.start_time LIKE '2099-09-20%'; DELETE FROM bookings WHERE start_time LIKE '2099-09-20%';"`,
    { stdio: "ignore" }
  );
  execSync(
    `docker exec studiohub-p45-helpdesk sh -c "rm -f /tmp/helpdesk_p45.sqlite* && php bin/migrate.php --apply"`,
    { stdio: "ignore" }
  );
}

async function loginInBrowser(page, email, password) {
  clearRateLimits();
  await page.goto(`${APP_URL}/login`, { waitUntil: "networkidle" });
  await page.locator('input[type="email"]').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await Promise.all([
    page.waitForResponse((res) => res.url().includes("/api/rest/auth/login") && res.status() === 200),
    page.getByRole("button", { name: /^Đăng nhập$/ }).click(),
  ]);
  await page.waitForFunction(() => !window.location.pathname.startsWith("/login"));
}

function rectsIntersect(a, b) {
  return !(a.right <= b.left || a.left >= b.right || a.bottom <= b.top || a.top >= b.bottom);
}

async function run() {
  mkdirSync(SCREENSHOT_DIR, { recursive: true });
  clearPrior2099DraftTestRows();
  execSync(
    `docker exec studiohub-p45-api php /var/www/html/bin/reconcile-host-finance.php --apply`,
    { stdio: "ignore" }
  );

  const localChrome = path.join(
    process.env.LOCALAPPDATA || "",
    "ms-playwright",
    "chromium-1255",
    "chrome-win64",
    "chrome.exe"
  );
  const sysChrome = "C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe";
  const executablePath = existsSync(localChrome) ? localChrome : existsSync(sysChrome) ? sysChrome : undefined;
  const browser = await chromium.launch({
    headless: true,
    ...(executablePath ? { executablePath } : {}),
  });

  const pageErrors = [];
  const server5xx = [];
  const track = (page, label) => {
    page.on("pageerror", (e) => pageErrors.push(`[${label}] ${e.message}`));
    page.on("response", (r) => {
      if (r.status() >= 500) server5xx.push(`[${label}] HTTP ${r.status()} ${r.url()}`);
    });
  };

  let passed = 0;
  const pass = (msg) => {
    console.log(`  [PASS] ${msg}`);
    passed += 1;
  };

  try {
    // 1. Host Smart Insight Dashboard & Vietnamese Report Q&A
    const hostCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const hostPage = await hostCtx.newPage();
    track(hostPage, "host-insights");

    await loginInBrowser(hostPage, "host1@studio.local", "password123");
    await hostPage.goto(`${APP_URL}/host/insights`, { waitUntil: "networkidle" });
    await hostPage.getByRole("heading", { name: "Phân tích thông minh" }).waitFor();

    const reportJson = await hostPage.evaluate(async () => {
      const r = await fetch("/api/rest/host/reports/summary?preset=month");
      return r.json();
    });
    const realizedVnd = Number(reportJson?.data?.financials?.host_realized_revenue ?? 0);
    const formattedVnd = `${realizedVnd.toLocaleString("vi-VN")}đ`;
    await hostPage.getByText(formattedVnd).first().waitFor();
    pass(`/host/insights displays exact Host realized revenue (${formattedVnd}) matching ReportingService`);

    const qInput = hostPage.getByLabel("Câu hỏi phân tích báo cáo");
    await qInput.fill("Doanh thu thực nhận tháng này là bao nhiêu?");
    await Promise.all([
      hostPage.waitForResponse(
        (res) => res.url().includes("/api/rest/host/insights/conversations/") && res.url().endsWith("/messages") && res.status() === 200
      ),
      hostPage.getByRole("button", { name: "Hỏi trợ lý" }).click(),
    ]);
    await hostPage.locator('[aria-label="Hội thoại phân tích thông minh"]').getByText(/get_revenue_summary/).first().waitFor();

    await qInput.fill("Chi tiết hơn theo từng phòng thì sao?");
    await Promise.all([
      hostPage.waitForResponse(
        (res) => res.url().includes("/api/rest/host/insights/conversations/") && res.url().endsWith("/messages") && res.status() === 200
      ),
      hostPage.getByRole("button", { name: "Hỏi trợ lý" }).click(),
    ]);
    await hostPage.locator('[aria-label="Hội thoại phân tích thông minh"]').getByText(/get_room_performance/).last().waitFor();
    await hostPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase5-host-insights.png"), fullPage: true });
    pass("Host Smart Insight Vietnamese Q&A & follow-up continuity verified in browser");
    await hostCtx.close();

    // 2. Customer "Hỗ trợ" badge non-overlap + Chat-to-Checkout E2E
    const custCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const custPage = await custCtx.newPage();
    track(custPage, "customer-chat-checkout");

    await loginInBrowser(custPage, "customer@studio.local", "password123");
    await custPage.goto(`${APP_URL}/rooms`, { waitUntil: "networkidle" });

    const compareButtons = custPage.locator('button[aria-label^="So sánh "]');
    const cmpCount = await compareButtons.count();
    assert.ok(cmpCount >= 2, "Expected at least 2 rooms with So sánh buttons on /rooms");
    await compareButtons.nth(0).click();
    await compareButtons.nth(1).click();

    const compareBar = custPage.locator('aside[aria-label="Thanh so sánh phòng Studio"]');
    const supportBtn = custPage.locator('button[aria-label="Mở hỗ trợ StudioHub"]');
    await compareBar.waitFor();
    await supportBtn.waitFor();

    const supportText = (await supportBtn.innerText()).trim();
    assert.ok(supportText.includes("Hỗ trợ"), `Expected support launcher text "Hỗ trợ", got "${supportText}"`);

    const deskSupportRect = await supportBtn.boundingBox();
    const deskBarRect = await compareBar.boundingBox();
    assert.ok(deskSupportRect && deskBarRect);
    const deskBoxA = { left: deskSupportRect.x, top: deskSupportRect.y, right: deskSupportRect.x + deskSupportRect.width, bottom: deskSupportRect.y + deskSupportRect.height };
    const deskBoxB = { left: deskBarRect.x, top: deskBarRect.y, right: deskBarRect.x + deskBarRect.width, bottom: deskBarRect.y + deskBarRect.height };
    assert.equal(rectsIntersect(deskBoxA, deskBoxB), false, "Desktop Hỗ trợ button must NOT overlap RoomComparisonBar");

    await custPage.setViewportSize({ width: 390, height: 844 });
    await custPage.waitForTimeout(200);
    const mobSupportRect = await supportBtn.boundingBox();
    const mobBarRect = await compareBar.boundingBox();
    assert.ok(mobSupportRect && mobBarRect);
    const mobBoxA = { left: mobSupportRect.x, top: mobSupportRect.y, right: mobSupportRect.x + mobSupportRect.width, bottom: mobSupportRect.y + mobSupportRect.height };
    const mobBoxB = { left: mobBarRect.x, top: mobBarRect.y, right: mobBarRect.x + mobBarRect.width, bottom: mobBarRect.y + mobBarRect.height };
    assert.equal(rectsIntersect(mobBoxA, mobBoxB), false, "Mobile Hỗ trợ button must NOT overlap RoomComparisonBar");
    await custPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase5-mobile-support-compare.png"), fullPage: false });
    pass("Support badge displays 'Hỗ trợ' and never overlaps RoomComparisonBar on desktop or mobile");

    await custPage.locator("button.compare-clear-btn").click();
    await custPage.setViewportSize({ width: 1280, height: 800 });

    // Open Hỗ trợ chat dialog
    await supportBtn.click();
    const dialog = custPage.locator("#studiohub-helpdesk");
    await dialog.waitFor({ state: "visible" });

    const msgInput = dialog.locator("#helpdesk-message");
    await msgInput.fill("Gợi ý giúp mình phòng thu âm hoặc studio phù hợp");
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes("/api/helpdesk/") && res.url().includes("/messages") && res.status() === 200),
      msgInput.press("Enter"),
    ]);
    await dialog.locator('a[href^="/rooms/"]').last().waitFor({ timeout: 10000 });
    pass("Authenticated chat assistant returned verified room discovery cards");

    await msgInput.fill("Tạo giúp mình bản nháp đặt phòng ngày 20/09/2099 lúc 10:00");
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes("/api/helpdesk/") && res.url().includes("/messages") && res.status() === 200),
      msgInput.press("Enter"),
    ]);
    const ctaLink = dialog.locator('a:has-text("Tiếp tục đặt phòng")').last();
    await ctaLink.waitFor({ timeout: 10000 });
    const deepLinkHref = await ctaLink.getAttribute("href");
    assert.match(deepLinkHref || "", /^\/rooms\/\d+\/book\?draftId=[a-f0-9]{32,64}$/);
    await custPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase5-chat-to-checkout.png"), fullPage: false });
    pass(`Chat-to-Checkout generated verified booking_draft card and deep link: ${deepLinkHref}`);

    // Click CTA and verify prefilled /rooms/{id}/book?draftId=...
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes("/api/rest/booking-drafts/") && res.status() === 200),
      ctaLink.click(),
    ]);
    await custPage.locator(".booking-draft-banner").getByText("Đã điền sẵn từ Trợ lý AI").waitFor();
    const dateVal = await custPage.locator('input[type="date"]').inputValue();
    assert.equal(dateVal, "2099-09-20", "Booking wizard date should prefill from server draft");
    await custPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase5-prefilled-booking.png"), fullPage: true });

    // Customer reviews/edits party size and note, agrees terms, submits booking
    const partyInput = custPage.locator('input[type="number"]').nth(1);
    const maxAttr = Number((await partyInput.getAttribute("max")) || "2");
    await partyInput.fill(String(Math.min(Math.max(1, maxAttr), 3)));
    await custPage.locator('textarea[name="note"]').fill("Phase 5 Chat-to-Checkout E2E test note");
    await custPage.locator('.checkbox-label input[type="checkbox"]').first().check();

    // Wait for quote card summary to be enabled before submitting
    await custPage.locator(".booking-cost-lines").waitFor({ timeout: 15000 });
    const [bookRes] = await Promise.all([
      custPage.waitForResponse((res) => res.url().includes("/api/rest/bookings") && !res.url().includes("check-availability") && res.request().method() === "POST"),
      custPage.locator('form.booking-flow-grid button[type="submit"]').click(),
    ]);
    assert.equal(bookRes.status(), 201, "Booking submission from converted draft must return 201");
    const bookJson = await bookRes.json();
    const bookingId = Number(bookJson?.data?.booking_id || 0);
    assert.ok(bookingId > 0, "Expected created booking_id");

    await custPage.waitForURL(new RegExp(`/payment/${bookingId}$`), { timeout: 10000 });
    await custPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${bookingId}/payments`) && res.status() === 201),
      custPage.getByRole("button", { name: "Mô phỏng trả cọc" }).click(),
    ]);
    await custPage.waitForURL(new RegExp(`/payment/${bookingId}/result$`), { timeout: 10000 });
    await custPage.getByText("Đã nhận kết quả thanh toán từ máy chủ").waitFor();
    await custPage.locator(".payment-badge").getByText(/Đã cọc|Đã đặt cọc|Đã thanh toán/).waitFor();
    pass(`Completed full Chat-to-Checkout -> Draft conversion -> Booking #${bookingId} -> Deposit Payment -> /result`);

    // Verify Host finance ledger reconciles cleanly
    execSync(`docker exec studiohub-p45-api php /var/www/html/bin/reconcile-host-finance.php --dry-run`, {
      stdio: "inherit",
    });
    pass("Post-Phase-5 E2E Host finance ledger reconciliation passed (--dry-run)");

    await custCtx.close();

    assert.equal(pageErrors.length, 0, `Browser pageerrors: ${JSON.stringify(pageErrors)}`);
    assert.equal(server5xx.length, 0, `HTTP 5xx errors: ${JSON.stringify(server5xx)}`);
    console.log(`\nALL PHASE 5 BROWSER E2E CHECKS PASSED (${passed} passed).`);
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error("PHASE 5 E2E FAILED:", err);
  process.exit(1);
});
