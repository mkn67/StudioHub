import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import { existsSync } from "node:fs";
import path from "node:path";
import { chromium } from "playwright";

const APP_URL = process.env.E2E_APP_URL || "http://127.0.0.1:13000";
const API_URL = process.env.E2E_API_URL || "http://127.0.0.1:18000";

const DB_CONTAINER = process.env.E2E_DB_CONTAINER || "studiohub-p23-db";
const API_CONTAINER = process.env.E2E_API_CONTAINER || "studiohub-p23-api";

function clearRateLimits() {
  execSync(
    `docker exec ${DB_CONTAINER} mysql -uroot -prootpass -e "DELETE FROM studio_backend_test.api_rate_limits;"`,
    { stdio: "ignore" }
  );
}

function futureHcmDate(daysAhead) {
  const now = Date.now() + 7 * 3600 * 1000 + daysAhead * 86400 * 1000;
  return new Date(now).toISOString().slice(0, 10);
}

async function apiJson(method, pathname, body = null, token = null) {
  const headers = { Accept: "application/json" };
  if (body !== null) headers["Content-Type"] = "application/json";
  if (token) headers["Authorization"] = `Bearer ${token}`;
  const res = await fetch(`${API_URL}${pathname}`, {
    method,
    headers,
    body: body !== null ? JSON.stringify(body) : undefined,
  });
  const json = await res.json().catch(() => ({}));
  return { status: res.status, json };
}

async function findFreeRoom1Day(minDaysAhead, startHour = 9, endHour = 11) {
  for (let offset = 0; offset < 200; offset++) {
    const day = futureHcmDate(minDaysAhead + offset);
    const { status, json } = await apiJson(
      "GET",
      `/api/rooms/1/calendar?from=${encodeURIComponent(day)}&to=${encodeURIComponent(day)}`
    );
    if (status !== 200) continue;
    const busy = json?.data?.busy_slots ?? [];
    const reqStart = new Date(`${day}T${String(startHour).padStart(2, "0")}:00:00+07:00`).getTime();
    const reqEndBuf = new Date(`${day}T${String(endHour).padStart(2, "0")}:00:00+07:00`).getTime() + 30 * 60 * 1000;
    const overlaps = busy.some((slot) => {
      const s = new Date(slot.busy_start.replace(" ", "T") + "+07:00").getTime();
      const e = new Date(slot.busy_end.replace(" ", "T") + "+07:00").getTime();
      return s < reqEndBuf && e > reqStart;
    });
    if (!overlaps) return day;
  }
  throw new Error("Could not find free future day on Room 1 for E2E");
}

function attachDiagnostics(page, label, errors, server5xx) {
  page.on("pageerror", (err) => errors.push(`[${label}] pageerror: ${err.message}`));
  page.on("response", (res) => {
    if (res.status() >= 500) {
      server5xx.push(`[${label}] HTTP ${res.status()} ${res.url()}`);
    }
  });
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

async function createBookingInBrowser(page, day, startTimeStr = "09:00", units = "2") {
  await page.goto(`${APP_URL}/rooms/1/book`, { waitUntil: "networkidle" });
  await page.locator("h1").waitFor();

  await page.locator(".booking-rate-card").first().click();
  await page.locator('input[type="date"]').fill(day);
  await page.locator('input[type="time"]').fill(startTimeStr);

  const unitsInput = page.locator('label:has-text("thuê") input[type="number"]');
  await unitsInput.fill(units);

  await page.locator(".booking-cost-lines dd").first().waitFor({ timeout: 10000 });
  const agreeCheckbox = page.locator('.checkbox-label input[type="checkbox"]').first();
  if (!(await agreeCheckbox.isChecked())) {
    await agreeCheckbox.check();
  }

  const submitBtn = page.getByRole("button", { name: "Tạo đơn giữ chỗ" });
  await submitBtn.waitFor({ state: "visible" });

  const [createRes] = await Promise.all([
    page.waitForResponse((res) => res.url().endsWith("/api/rest/bookings") && res.request().method() === "POST"),
    submitBtn.click(),
  ]);
  assert.equal(createRes.status(), 201, `Expected booking creation 201, got ${createRes.status()}`);
  const payload = await createRes.json();
  const bookingId = Number(payload?.data?.booking_id ?? payload?.booking_id);
  assert.ok(bookingId > 0, "Booking ID returned after UI submission");

  await page.waitForURL(new RegExp(`/payment/${bookingId}$`), { timeout: 10000 });
  return bookingId;
}

async function run() {
  const localChrome = path.join(
    process.env.LOCALAPPDATA || "",
    "ms-playwright",
    "chromium-1255",
    "chrome-win64",
    "chrome.exe"
  );
  const launchOpts = existsSync(localChrome)
    ? { headless: true, executablePath: localChrome }
    : { headless: true };

  const browser = await chromium.launch(launchOpts);
  const pageErrors = [];
  const server5xx = [];
  let passed = 0;
  const pass = (msg) => {
    console.log(`  [PASS] ${msg}`);
    passed++;
  };

  try {
    console.log("=== STARTING PHASE 1 BROWSER E2E (PLAYWRIGHT CHROMIUM) ===");
    const custCtx = await browser.newContext();
    const custPage = await custCtx.newPage();
    custPage.on("dialog", (dialog) => dialog.accept());
    attachDiagnostics(custPage, "customer", pageErrors, server5xx);

    await loginInBrowser(custPage, "customer@studio.local", "password123");
    pass("Customer logged in cleanly in browser");

    console.log("\n--- Scenario A: Customer Booking -> Payment -> Result -> Reload ---");
    const dayA = await findFreeRoom1Day(500, 9, 11);
    const idA = await createBookingInBrowser(custPage, dayA, "09:00", "2");
    pass(`Scenario A: Customer created booking #${idA} for ${dayA} 09:00-11:00 and navigated to /payment/${idA}`);

    await custPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}/payments`) && res.status() === 201),
      custPage.getByRole("button", { name: "Mô phỏng trả cọc" }).click(),
    ]);
    await custPage.waitForURL(new RegExp(`/payment/${idA}/result$`), { timeout: 10000 });
    await custPage.locator(".payment-badge").getByText(/Đã cọc|Đã đặt cọc/).waitFor();
    assert.equal(await custPage.getByText("Đã nhận kết quả thanh toán từ máy chủ").count(), 0);
    pass("Scenario A: Deposit payment redirected to /result with the payment status badge");

    await custPage.reload({ waitUntil: "networkidle" });
    await custPage.locator(".payment-badge").getByText(/Đã cọc|Đã đặt cọc/).waitFor();
    assert.equal(await custPage.getByText("Đã nhận kết quả thanh toán từ máy chủ").count(), 0);
    pass("Scenario A: /payment/{id}/result state persisted across full browser reload");

    await custPage.getByRole("link", { name: "Xem chi tiết đơn" }).click();
    await custPage.waitForURL(new RegExp(`/my-bookings/${idA}$`));
    await custPage.getByText("Đã ghi nhận thanh toán · đang chờ Studio xác nhận").waitFor();
    await custPage.locator(".payment-badge").getByText(/Đã cọc|Đã đặt cọc/).waitFor();
    pass("Scenario A: /my-bookings/{id} displays server-backed booking and payment status");

    console.log("\n--- Scenario B: Failed Sandbox Payment & Retry Visibility ---");
    const dayB = await findFreeRoom1Day(510, 9, 11);
    const idB = await createBookingInBrowser(custPage, dayB, "09:00", "2");

    await custPage.route(`**/api/rest/bookings/${idB}/payments`, async (route) => {
      const req = route.request();
      const postJson = JSON.parse(req.postData() || "{}");
      postJson.simulate_outcome = "failed";
      await route.continue({ postData: JSON.stringify(postJson) });
    }, { times: 1 });

    await custPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idB}/payments`) && res.status() === 201),
      custPage.getByRole("button", { name: "Mô phỏng trả cọc" }).click(),
    ]);
    await custPage.getByText(/Thanh toán mô phỏng thất bại/).waitFor();
    pass("Scenario B: Failed payment displays error banner and keeps booking on payment step");

    await custPage.goto(`${APP_URL}/payment/${idB}/result`, { waitUntil: "networkidle" });
    await custPage.reload({ waitUntil: "networkidle" });
    await custPage.getByText("Thanh toán chưa thành công").waitFor();
    await custPage.getByRole("link", { name: "Quay lại thanh toán" }).waitFor();
    pass("Scenario B: /payment/{id}/result after reload shows failure & retry link");

    console.log("\n--- Scenario C: Booking Expiration & Slot Release ---");
    const dayC = await findFreeRoom1Day(520, 13, 15);
    const idC = await createBookingInBrowser(custPage, dayC, "13:00", "2");

    execSync(
      `docker exec ${DB_CONTAINER} mysql -uroot -prootpass -e "UPDATE studio_backend_test.bookings SET expires_at = '2026-01-01 00:00:00' WHERE booking_id = ${idC};"`,
      { stdio: "ignore" }
    );
    execSync(`docker exec ${API_CONTAINER} php bin/expire-bookings.php`, { stdio: "ignore" });

    await custPage.goto(`${APP_URL}/my-bookings/${idC}`, { waitUntil: "networkidle" });
    await custPage.reload({ waitUntil: "networkidle" });
    await custPage.locator(".booking-status-pill").getByText("Hết hạn").waitFor();
    const { status: availAfterExpStatus } = await apiJson("POST", "/api/bookings/check-availability", {
      room_id: 1,
      rate_id: 1,
      start_time: `${dayC} 13:00:00`,
      end_time: `${dayC} 15:00:00`,
    });
    assert.equal(availAfterExpStatus, 200, "Expired booking must free the time slot");
    pass("Scenario C: Expired booking rendered in browser UI and room slot released (HTTP 200)");

    console.log("\n--- Scenario D: Customer Cancellation & Refund Persistence ---");
    const dayD = await findFreeRoom1Day(530, 9, 11);
    const idD = await createBookingInBrowser(custPage, dayD, "09:00", "2");
    await custPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idD}/payments`) && res.status() === 201),
      custPage.getByRole("button", { name: "Mô phỏng trả cọc" }).click(),
    ]);
    await custPage.waitForURL(new RegExp(`/payment/${idD}/result$`));
    await custPage.getByRole("link", { name: "Xem chi tiết đơn" }).click();
    await custPage.waitForURL(new RegExp(`/my-bookings/${idD}$`));

    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idD}/cancel`) && res.status() === 200),
      custPage.getByRole("button", { name: "Hủy đơn" }).click(),
    ]);
    await custPage.reload({ waitUntil: "networkidle" });
    await custPage.locator(".booking-status-pill").getByText("Đã hủy").waitFor();
    await custPage.locator(".payment-badge").getByText(/Đã hoàn tiền/).waitFor();
    pass("Scenario D: Customer cancellation & refund state persisted across browser reload");

    console.log("\n--- Host 1 Lifecycle, /host/finance & Partial Refund ---");
    const host1Ctx = await browser.newContext();
    const host1Page = await host1Ctx.newPage();
    host1Page.on("dialog", (dialog) => dialog.accept());
    attachDiagnostics(host1Page, "host1", pageErrors, server5xx);
    await loginInBrowser(host1Page, "host1@studio.local", "password123");

    await host1Page.goto(`${APP_URL}/host/bookings/${idA}`, { waitUntil: "networkidle" });
    await Promise.all([
      host1Page.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}/status`) && res.status() === 200),
      host1Page.getByRole("button", { name: "Đã xác nhận" }).click(),
    ]);
    await host1Page.reload({ waitUntil: "networkidle" });
    await host1Page.locator(".booking-status-pill").getByText("Đã xác nhận").waitFor();
    pass(`Host 1 confirmed booking #${idA}`);

    await Promise.all([
      host1Page.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}/status`) && res.status() === 200),
      host1Page.getByRole("button", { name: "Đã nhận phòng" }).click(),
    ]);
    await host1Page.locator(".booking-status-pill").getByText("Đã nhận phòng").waitFor();
    pass(`Host 1 checked-in booking #${idA}`);

    await custPage.goto(`${APP_URL}/my-bookings/${idA}`, { waitUntil: "networkidle" });
    await custPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
    await Promise.all([
      custPage.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}/payments`) && res.status() === 201),
      custPage.getByRole("button", { name: /Mô phỏng trả phần còn lại/ }).click(),
    ]);
    await custPage.locator(".payment-badge").getByText("Đã thanh toán").waitFor();
    pass(`Customer paid remaining balance for booking #${idA}`);

    await host1Page.reload({ waitUntil: "networkidle" });
    await host1Page.getByRole("button", { name: "Hoàn thành" }).click();
    await Promise.all([
      host1Page.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}/status`) && res.status() === 200),
      host1Page.getByRole("button", { name: "Xác nhận hoàn thành" }).click(),
    ]);
    await host1Page.locator(".booking-status-pill").getByText("Hoàn thành").waitFor();
    pass(`Host 1 completed booking #${idA}`);

    await host1Page.goto(`${APP_URL}/host/finance`, { waitUntil: "networkidle" });
    await host1Page.getByRole("heading", { name: "Số dư & hoàn tiền (Mô phỏng)" }).waitFor();
    await host1Page.getByText("Khớp toàn bộ giao dịch").waitFor();
    await host1Page.getByRole("button", { name: "Xem" }).first().click();
    await host1Page.getByText("Idempotency key:").waitFor();
    await host1Page.keyboard.press("Escape");
    await host1Page.getByRole("tab", { name: "Lịch sử hoàn tiền" }).click();
    await host1Page.getByText("customer_cancelled").first().waitFor();
    pass("Host 1 verified /host/finance KPIs, reconciliation, ledger detail, and refund history");

    await host1Page.goto(`${APP_URL}/host/bookings/${idA}`, { waitUntil: "networkidle" });
    await host1Page.locator('label:has-text("Số tiền hoàn (VND)") input').fill("50000");
    await host1Page.locator('label:has-text("Lý do") input').fill("host_e2e_partial");
    await Promise.all([
      host1Page.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}/refunds`) && res.status() === 201),
      host1Page.getByRole("button", { name: "Thực hiện hoàn tiền" }).click(),
    ]);
    await host1Page.reload({ waitUntil: "networkidle" });
    await host1Page.locator(".payment-badge").getByText("Đã hoàn một phần").waitFor();
    await host1Page.getByText("host_e2e_partial").waitFor();
    pass("Host 1 issued partial manual refund (50,000 VND) and state persisted across reload");

    await host1Page.goto(`${APP_URL}/host/finance`, { waitUntil: "networkidle" });
    await host1Page.getByText("Khớp toàn bộ giao dịch").waitFor();
    pass("Host 1 ledger remains 100% reconciled after partial refund");

    console.log("\n--- Host 2 Isolation Verification ---");
    const host2Ctx = await browser.newContext();
    const host2Page = await host2Ctx.newPage();
    attachDiagnostics(host2Page, "host2", pageErrors, server5xx);
    await loginInBrowser(host2Page, "host2@studio.local", "password123");

    const forbiddenPromise = host2Page.waitForResponse((res) => res.url().includes(`/api/rest/bookings/${idA}`));
    await host2Page.goto(`${APP_URL}/host/bookings/${idA}`, { waitUntil: "networkidle" });
    const forbiddenRes = await forbiddenPromise;
    assert.equal(forbiddenRes.status(), 403, `Expected HTTP 403 for Host 2 accessing Host 1 booking, got ${forbiddenRes.status()}`);
    await host2Page.locator('p.note[role="alert"]').first().waitFor();
    pass("Host 2 received HTTP 403 and error alert when accessing Host 1 booking");

    await host2Page.goto(`${APP_URL}/host/finance`, { waitUntil: "networkidle" });
    await host2Page.getByRole("heading", { name: "Số dư & hoàn tiền (Mô phỏng)" }).waitFor();
    const bodyTextH2 = await host2Page.locator("body").innerText();
    assert.ok(!bodyTextH2.includes("host_e2e_partial"), "Host 2 must never see Host 1 refund entries");
    pass("Host 2 /host/finance isolated from Host 1 ledger data");

    console.log("\n--- Admin Booking Supervision Visibility ---");
    const adminCtx = await browser.newContext();
    const adminPage = await adminCtx.newPage();
    attachDiagnostics(adminPage, "admin", pageErrors, server5xx);
    await loginInBrowser(adminPage, "admin@studio.local", "password123");

    await adminPage.goto(`${APP_URL}/admin/bookings`, { waitUntil: "networkidle" });
    await adminPage.getByRole("link", { name: new RegExp(`BK-.*-${String(idA).padStart(4, "0")}`) }).first().waitFor();
    await adminPage.goto(`${APP_URL}/admin/bookings/${idA}`, { waitUntil: "networkidle" });
    await adminPage.getByText("Hoàn thành").first().waitFor();
    await adminPage.getByText("Đã hoàn một phần").first().waitFor();
    await adminPage.getByText("host_e2e_partial").waitFor();
    pass(`Admin /admin/bookings and /admin/bookings/${idA} display accurate backend booking & payment states`);

    assert.equal(pageErrors.length, 0, `Unexpected browser pageerrors: ${JSON.stringify(pageErrors)}`);
    assert.equal(server5xx.length, 0, `Unexpected HTTP 5xx responses: ${JSON.stringify(server5xx)}`);
    pass("Zero uncaught browser pageerrors and zero HTTP 5xx responses across all contexts");

    await custCtx.close();
    await host1Ctx.close();
    await host2Ctx.close();
    await adminCtx.close();

    console.log(`\n=== PHASE 1 BROWSER E2E SUMMARY: ${passed} / ${passed} checks passed ===`);
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error("\n[FAIL] Phase 1 Browser E2E Error:", err);
  process.exit(1);
});
