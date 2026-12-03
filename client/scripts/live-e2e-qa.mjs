import assert from "node:assert/strict";
import { chromium, expect } from "@playwright/test";

const BASE = (process.env.E2E_BASE_URL || "http://localhost:3000").replace(/\/+$/, "");
const API_BASE = (process.env.E2E_API_URL || "http://localhost:8000").replace(/\/+$/, "");

function futureDateStr(daysFromNow) {
  const d = new Date(Date.now() + daysFromNow * 86400000 + 7 * 3600000);
  return d.toISOString().slice(0, 10);
}

async function launchBrowser() {
  const executablePath = process.env.CHROMIUM_PATH || undefined;
  return chromium.launch({
    headless: true,
    ...(executablePath ? { executablePath } : {}),
  });
}

async function loginViaUi(page, email, password) {
  await page.goto(`${BASE}/login`, { waitUntil: "networkidle" });
  await page.locator("#email").fill(email);
  await page.locator("#password").fill(password);
  await page.locator('#main-content button[type="submit"]').click();
  await page.waitForURL(url => !url.pathname.startsWith("/login"), { timeout: 15000 });
}

const browser = await launchBrowser();
const pageErrors = [];

try {
  // 1. Guest: Helpdesk + Room Policy display
  const guestCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const guestPage = await guestCtx.newPage();
  guestPage.on("pageerror", e => pageErrors.push(`guest: ${e.message}`));

  await guestPage.goto(`${BASE}/`, { waitUntil: "networkidle" });
  const launcher = guestPage.getByRole("button", { name: "Mở hỗ trợ StudioHub", exact: true });
  await launcher.click();
  const helpdeskPanel = guestPage.locator("#studiohub-helpdesk");
  await expect(helpdeskPanel).toContainText("Khách · Khám phá Studio");
  await expect(helpdeskPanel.locator("textarea")).toBeEnabled();

  const convPromise = guestPage.waitForResponse(
    r => r.url().endsWith("/api/helpdesk/conversations") && r.request().method() === "POST"
  );
  await helpdeskPanel.locator("textarea").fill("Studio có phòng nào mở?");
  await helpdeskPanel.locator("textarea").press("Enter");
  const convRes = await convPromise;
  assert.equal(convRes.status(), 201, "Guest Helpdesk should create conversation with HTTP 201");

  await guestPage.goto(`${BASE}/rooms/1`, { waitUntil: "networkidle" });
  await expect(guestPage.locator("#room-policies")).toContainText("Đổi lịch trước");
  await expect(guestPage.locator("#room-policies")).toContainText("Hoạt động");
  await guestCtx.close();

  // 2. Customer + Host contexts: Booking -> Payment -> Reschedule -> Notification -> Complete w/ Overtime -> Reports
  const customerCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const customerPage = await customerCtx.newPage();
  customerPage.on("pageerror", e => pageErrors.push(`customer: ${e.message}`));
  await loginViaUi(customerPage, "customer@studio.local", "password123");
  await expect(customerPage.locator('button[aria-label^="Thông báo"]')).toBeVisible();

  const hostCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const hostPage = await hostCtx.newPage();
  hostPage.on("pageerror", e => pageErrors.push(`host: ${e.message}`));
  await loginViaUi(hostPage, "host1@studio.local", "password123");

  // Find 3 distinct future dates on room 1 with zero busy slots so repeat E2E runs never collide
  const calStart = futureDateStr(2);
  const calEnd = futureDateStr(60);
  const calJson = await (await fetch(`${API_BASE}/api/rooms/1/calendar?from=${calStart}&to=${calEnd}`)).json();
  assert.equal(calJson?.status, "success", `Calendar fetch failed: ${JSON.stringify(calJson)}`);
  const busyDates = new Set(
    (calJson?.data?.busy_slots ?? []).map(s => String(s.busy_start).slice(0, 10))
  );
  const freeDates = [];
  for (let d = 5; d <= 58 && freeDates.length < 3; d++) {
    const candidate = futureDateStr(d);
    if (!busyDates.has(candidate)) freeDates.push(candidate);
  }
  assert.equal(freeDates.length, 3, "Expected at least 3 free dates on room 1");
  const [initialDate, rescheduleDate, refundTestDate] = freeDates;

  await customerPage.goto(`${BASE}/rooms/1/book`, { waitUntil: "networkidle" });
  const quotePromise = customerPage.waitForResponse(
    r => r.url().includes("/bookings/check-availability") && r.request().method() === "POST"
  );
  await customerPage.locator('input[type="date"]').fill(initialDate);
  const timeInput = customerPage.locator('input[type="time"]');
  if (await timeInput.count()) await timeInput.fill("09:00");
  await quotePromise;

  const phoneInput = customerPage.locator('input[name="customer_phone"]');
  if (await phoneInput.count() && !(await phoneInput.inputValue())) {
    await phoneInput.fill("0901234567");
  }
  await customerPage.getByLabel("Tôi đã kiểm tra thời gian, giá và nội quy Studio.").check();

  const createBtn = customerPage.getByRole("button", { name: "Tạo đơn giữ chỗ" });
  await expect(createBtn).toBeEnabled({ timeout: 10000 });
  await createBtn.click();
  await customerPage.waitForURL(/\/payment\/\d+/, { timeout: 15000 });
  const bookingId = customerPage.url().match(/\/payment\/(\d+)/)?.[1];
  assert.ok(bookingId, "Expected bookingId in /payment/{id} URL");

  // Pay deposit (sandbox)
  await customerPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
  await customerPage.getByRole("button", { name: "Mô phỏng trả cọc" }).click();
  await expect(customerPage.locator(".payment-badge")).toContainText("Đã cọc", { timeout: 10000 });

  // Reschedule once before deadline
  await customerPage.goto(`${BASE}/my-bookings/${bookingId}`, { waitUntil: "networkidle" });
  await customerPage.getByRole("button", { name: "Đổi lịch" }).click();
  await customerPage.locator('.booking-policy-summary input[type="date"]').fill(rescheduleDate);
  await customerPage.locator('.booking-policy-summary input[type="time"]').fill("10:00");
  await customerPage.getByRole("button", { name: "Xác nhận đổi lịch" }).click();
  await expect(customerPage.getByRole("button", { name: "Đổi lịch", exact: true })).toHaveCount(0, { timeout: 10000 });

  // Host checks NotificationBell, confirms, checks-in, completes after remaining payment
  await hostPage.goto(`${BASE}/host`, { waitUntil: "networkidle" });
  const hostBell = hostPage.locator('button[aria-label^="Thông báo"]');
  await expect(hostBell).toBeVisible();
  await hostBell.click();
  await expect(hostPage.getByRole("dialog", { name: "Danh sách thông báo" })).toContainText("đổi lịch", { timeout: 10000 });

  await hostPage.goto(`${BASE}/host/bookings/${bookingId}`, { waitUntil: "networkidle" });
  await hostPage.getByRole("button", { name: "Đã xác nhận" }).click();
  await expect(hostPage.getByRole("button", { name: "Đã nhận phòng" })).toBeVisible({ timeout: 10000 });

  // Customer pays remaining balance so Host can complete
  await customerPage.reload({ waitUntil: "networkidle" });
  await customerPage.getByLabel("Tôi hiểu đây là thanh toán sandbox.").check();
  await customerPage.getByRole("button", { name: "Mô phỏng trả phần còn lại" }).click();
  await expect(customerPage.locator(".payment-badge")).toContainText("Đã thanh toán", { timeout: 10000 });

  // Host checks in then completes with 35 minutes overtime
  await hostPage.reload({ waitUntil: "networkidle" });
  await hostPage.getByRole("button", { name: "Đã nhận phòng" }).click();
  await expect(hostPage.getByRole("button", { name: "Hoàn thành" })).toBeVisible({ timeout: 10000 });
  await hostPage.getByRole("button", { name: "Hoàn thành" }).click();
  await hostPage.locator('input[type="number"]').fill("35");
  await hostPage.getByRole("button", { name: "Xác nhận hoàn thành" }).click();
  await expect(hostPage.locator(".booking-status-explainer")).toContainText("Hoàn thành", { timeout: 10000 });

  await hostPage.goto(`${BASE}/host/reports`, { waitUntil: "networkidle" });
  await expect(hostPage.locator("#main-content")).not.toBeEmpty();

  await customerCtx.close();
  await hostCtx.close();

  // 3. Admin: verify seeded refund exception list & live sync of bookings.payment_status via reconciliation
  const custLoginRes = await fetch(`${API_BASE}/api/auth/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ email: "customer@studio.local", password: "password123" }),
  });
  const custToken = (await custLoginRes.json()).data.token;
  const bRes = await fetch(`${API_BASE}/api/bookings`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${custToken}` },
    body: JSON.stringify({
      room_id: 1,
      rate_id: 1,
      start_time: `${refundTestDate} 09:00:00`,
      end_time: `${refundTestDate} 11:00:00`,
      party_size: 2,
      customer_name: "Demo Customer",
      customer_phone: "0901234567",
      customer_email: "customer@studio.local",
      note: "E2E [SIMULATE_REFUND_PENDING]",
    }),
  });
  assert.equal(bRes.status, 201, "Expected disposable refund-test booking to succeed");
  const refundBooking = (await bRes.json()).data;
  const refundBookingId = refundBooking.booking_id;
  await fetch(`${API_BASE}/api/bookings/${refundBookingId}/payments`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${custToken}` },
    body: JSON.stringify({ payment_type: "deposit", payment_method: "sandbox_qr" }),
  });
  await fetch(`${API_BASE}/api/bookings/${refundBookingId}/cancel`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${custToken}` },
  });

  const adminCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const adminPage = await adminCtx.newPage();
  adminPage.on("pageerror", e => pageErrors.push(`admin: ${e.message}`));
  await loginViaUi(adminPage, "admin@studio.local", "password123");
  await adminPage.goto(`${BASE}/admin/refunds`, { waitUntil: "networkidle" });
  await expect(adminPage.locator("#main-content")).toContainText(/SH-SEED-RF-/, { timeout: 10000 });
  await expect(adminPage.locator("#main-content")).toContainText(refundBooking.booking_code, { timeout: 10000 });

  // Reconcile that newly cancelled booking's pending refund via Admin API and confirm payment_status syncs to 'refunded'
  const admLoginRes = await fetch(`${API_BASE}/api/auth/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ email: "admin@studio.local", password: "password123" }),
  });
  const admToken = (await admLoginRes.json()).data.token;
  const exList = (await (await fetch(`${API_BASE}/api/admin/refund-exceptions?limit=50`, {
    headers: { Authorization: `Bearer ${admToken}` },
  })).json()).data.items;
  const targetCase = exList.find(item => item.reference_code === refundBooking.booking_code);
  assert.ok(targetCase, "Expected disposable pending refund case in /api/admin/refund-exceptions");
  const actRes = await fetch(`${API_BASE}/api/admin/refund-exceptions/${targetCase.case_id}/actions`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${admToken}` },
    body: JSON.stringify({ action: "confirm_succeeded", evidence_reference: `E2E-TX-${Date.now()}` }),
  });
  assert.equal(actRes.status, 200, "Admin confirm_succeeded must return 200");
  const syncedBooking = (await (await fetch(`${API_BASE}/api/bookings/${refundBookingId}`, {
    headers: { Authorization: `Bearer ${custToken}` },
  })).json()).data;
  assert.equal(syncedBooking.payment_status, "refunded", "bookings.payment_status must sync to refunded");
  await adminCtx.close();

  // 4. Forgot -> Reset password (sandbox disposable user)
  const resetCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const resetPage = await resetCtx.newPage();
  resetPage.on("pageerror", e => pageErrors.push(`reset: ${e.message}`));
  const disposableEmail = `e2e-reset-${Date.now()}@studio.local`;
  const regRes = await fetch(`${API_BASE}/api/auth/register`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      full_name: "E2E Reset User",
      email: disposableEmail,
      password: "Password123!",
    }),
  });
  assert.equal(regRes.status, 201, "Expected disposable customer register to succeed");

  await resetPage.goto(`${BASE}/forgot-password`, { waitUntil: "networkidle" });
  await resetPage.locator("#reset-email").fill(disposableEmail);
  await resetPage.locator('#main-content button[type="submit"]').click();
  await expect(resetPage.locator("#reset-code")).toBeVisible({ timeout: 10000 });
  await resetPage.locator("#reset-password").fill("NewPassword123!");
  await resetPage.locator('#main-content button[type="submit"]').click();
  await expect(resetPage.getByRole("link", { name: "Đăng nhập bằng mật khẩu mới" })).toBeVisible({ timeout: 10000 });
  await loginViaUi(resetPage, disposableEmail, "NewPassword123!");
  await resetCtx.close();

  assert.deepEqual(pageErrors, []);
  console.log(JSON.stringify({ ok: true, bookingId, initialDate, rescheduleDate, pageErrors: 0 }));
} finally {
  await browser.close();
}
