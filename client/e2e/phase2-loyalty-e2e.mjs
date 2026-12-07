import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import { existsSync } from "node:fs";
import path from "node:path";
import { chromium } from "playwright";

const APP_URL = process.env.E2E_APP_URL || "http://127.0.0.1:13000";
const DB_CONTAINER = process.env.E2E_DB_CONTAINER || "studiohub-p23-db";

function clearRateLimits() {
  execSync(
    `docker exec ${DB_CONTAINER} mysql -uroot -prootpass -e "DELETE FROM studio_backend_test.api_rate_limits;"`,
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

async function checkRemovedLoyaltyPage(page, workspace, label) {
  for (const section of ["loyalty", "promotions"]) {
    await page.goto(`${APP_URL}/${workspace}/${section}`, { waitUntil: "networkidle" });
    await page.getByRole("heading", { name: "Không tìm thấy trang" }).waitFor();
    assert.equal(await page.getByRole("link", { name: label, exact: true }).count(), 0);
    assert.equal(await page.locator(`a[href='/${workspace}/loyalty']`).count(), 0);
  }
}

async function run() {
  const localChrome = path.join(
    process.env.LOCALAPPDATA || "",
    "ms-playwright",
    "chromium-1255",
    "chrome-win64",
    "chrome.exe"
  );
  const browser = await chromium.launch(
    existsSync(localChrome) ? { headless: true, executablePath: localChrome } : { headless: true }
  );
  const pageErrors = [];
  const server5xx = [];
  let passed = 0;
  const pass = (msg) => {
    console.log(`  [PASS] ${msg}`);
    passed++;
  };

  try {
    console.log("=== STARTING PHASE 2 VOUCHER-FREE LOYALTY BROWSER E2E ===");

    const hostCtx = await browser.newContext();
    const hostPage = await hostCtx.newPage();
    hostPage.on("pageerror", (e) => pageErrors.push(e.message));
    hostPage.on("response", (r) => { if (r.status() >= 500) server5xx.push(`${r.status()} ${r.url()}`); });
    await loginInBrowser(hostPage, "host1@studio.local", "password123");
    await checkRemovedLoyaltyPage(hostPage, "host", "Ưu đãi khách quen");
    pass("Host loyalty navigation and legacy routes are removed");

    // 2. Customer loyalty profile page (/profile/loyalty) & booking wizard benefit selector
    const custCtx = await browser.newContext();
    const custPage = await custCtx.newPage();
    custPage.on("pageerror", (e) => pageErrors.push(e.message));
    custPage.on("response", (r) => { if (r.status() >= 500) server5xx.push(`${r.status()} ${r.url()}`); });
    await loginInBrowser(custPage, "customer@studio.local", "password123");

    await custPage.goto(`${APP_URL}/profile/loyalty`, { waitUntil: "networkidle" });
    await custPage.getByRole("heading", { name: "Hạng thành viên & Điểm thưởng" }).waitFor();
    await custPage.locator('[data-testid="loyalty-points-balance"]').waitFor();
    await custPage.getByText("Lộ trình các hạng thành viên").waitFor();
    const custLoyaltyBody = await custPage.locator("body").innerText();
    assert.ok(!/Ví voucher|Đổi điểm lấy ưu đãi|Mã giảm giá/i.test(custLoyaltyBody), "Customer loyalty page must have zero voucher UI");
    pass("Customer /profile/loyalty renders tier, progress, points ledger without voucher UI");

    await custPage.goto(`${APP_URL}/rooms/1/book`, { waitUntil: "networkidle" });
    await custPage.locator(".booking-cost-lines, .booking-quote-error").first().waitFor();
    const bookingBody = await custPage.locator("body").innerText();
    assert.ok(!/Nhập mã|voucher/i.test(bookingBody), "Booking wizard must have zero voucher inputs");
    assert.ok(!/khách quen/i.test(bookingBody), "Booking wizard must omit returning-customer offers");
    pass("Booking wizard omits returning-customer offers and voucher inputs");

    const adminCtx = await browser.newContext();
    const adminPage = await adminCtx.newPage();
    adminPage.on("pageerror", (e) => pageErrors.push(e.message));
    await loginInBrowser(adminPage, "admin@studio.local", "password123");
    await checkRemovedLoyaltyPage(adminPage, "admin", "Hạng thành viên & Điểm");
    pass("Admin loyalty navigation and legacy routes are removed");

    await adminPage.getByRole("link", { name: "Phân quyền", exact: true }).click();
    await adminPage.getByRole("heading", { name: "Phân công vai trò tài khoản" }).waitFor();
    assert.equal(await adminPage.getByText("Phạm vi phân quyền hiện tại", { exact: true }).count(), 0);
    pass("Admin permissions keeps role assignment and omits the removed panel");

    assert.equal(pageErrors.length, 0, `Page errors: ${JSON.stringify(pageErrors)}`);
    assert.equal(server5xx.length, 0, `HTTP 5xx errors: ${JSON.stringify(server5xx)}`);
    pass("Zero browser pageerrors and zero HTTP 5xx errors");

    await hostCtx.close();
    await custCtx.close();
    await adminCtx.close();
    console.log(`\n=== PHASE 2 LOYALTY E2E SUMMARY: ${passed} / ${passed} checks passed ===`);
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error("\n[FAIL] Phase 2 Loyalty E2E Error:", err);
  process.exit(1);
});
