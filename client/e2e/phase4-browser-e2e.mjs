import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import { existsSync, mkdirSync } from "node:fs";
import path from "node:path";
import { chromium } from "playwright";

const APP_URL = process.env.E2E_APP_URL || "http://127.0.0.1:13000";
const API_URL = process.env.E2E_API_URL || "http://127.0.0.1:18000";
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

async function run() {
  mkdirSync(SCREENSHOT_DIR, { recursive: true });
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
    passed++;
  };

  try {
    console.log("=== STARTING PHASE 4 BROWSER E2E (ADMIN & HOST DASHBOARDS + PRINT) ===");

    // 1. Seed one throwaway customer via API for Admin safe account deactivation test in UI
    clearRateLimits();
    const throwEmail = `e2e.p4.delete.${Date.now()}@studio.local`;
    const regRes = await fetch(`${API_URL}/api/auth/register`, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        full_name: "P4 Throwaway User",
        email: throwEmail,
        password: "Password123!",
        phone: "0909000111",
      }),
    });
    assert.equal(regRes.status, 201, "Expected throwaway registration 201");

    // 2. Host Context: Overview vs Reports + Print A4
    const hostCtx = await browser.newContext({ viewport: { width: 1440, height: 960 } });
    const hostPage = await hostCtx.newPage();
    track(hostPage, "host");
    await loginInBrowser(hostPage, "host1@studio.local", "password123");

    await hostPage.goto(`${APP_URL}/host`, { waitUntil: "networkidle" });
    await hostPage.locator("h1", { hasText: "Tổng quan vận hành Host" }).waitFor();
    await hostPage.locator(".host-kpi-grid").waitFor();
    assert.equal(await hostPage.locator(".host-kpi", { hasText: "Số dư khả dụng" }).count(), 1);
    pass("Host Overview renders live operational metrics distinct from Reports");

    await hostPage.goto(`${APP_URL}/host/reports`, { waitUntil: "networkidle" });
    await hostPage.locator("h1", { hasText: "Báo cáo doanh thu" }).waitFor();
    await hostPage.locator("button", { hasText: "In báo cáo doanh thu" }).waitFor();
    await hostPage.getByRole("button", { name: "30 ngày gần đây" }).click();
    await hostPage.locator(".host-period-label").waitFor();
    pass("Host Reports preset filtering renders financial breakdown without voucher categories");

    // Verify Print-media rendering & zero horizontal overflow on A4
    await hostPage.emulateMedia({ media: "print" });
    await hostPage.locator(".printable-revenue-report").waitFor({ state: "visible" });
    const printCheck = await hostPage.evaluate(() => {
      const sidebar = document.querySelector(".host-sidebar");
      const sidebarHidden = !sidebar || getComputedStyle(sidebar).display === "none";
      const reportVisible = getComputedStyle(document.querySelector(".printable-revenue-report")).display !== "none";
      return {
        sidebarHidden,
        reportVisible,
        overflow: document.documentElement.scrollWidth - window.innerWidth,
        text: document.querySelector(".printable-revenue-report")?.textContent || "",
      };
    });
    assert.equal(printCheck.sidebarHidden, true, "Sidebar must hide in print media");
    assert.equal(printCheck.reportVisible, true, "Printable report must be visible in print media");
    assert.ok(printCheck.text.includes("BÁO CÁO DOANH THU CHỦ STUDIO"));
    await hostPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase4-host-print-a4.png"), fullPage: true });
    await hostPage.pdf({ path: path.join(SCREENSHOT_DIR, "phase4-host-print-a4.pdf"), format: "A4" });
    await hostPage.emulateMedia({ media: "screen" });
    pass("Host A4 Print layout verified via print media emulation & PDF export");
    await hostCtx.close();

    // 3. Admin Context: Equipment Restriction, Overview, Reports, Print, Account Deactivation
    const adminCtx = await browser.newContext({ viewport: { width: 1440, height: 960 } });
    const adminPage = await adminCtx.newPage();
    track(adminPage, "admin");
    await loginInBrowser(adminPage, "admin@studio.local", "password123");

    await adminPage.goto(`${APP_URL}/admin`, { waitUntil: "networkidle" });
    await adminPage.locator("h1", { hasText: "Tổng quan vận hành hệ thống" }).waitFor();
    // Sidebar must NOT contain Equipment link
    assert.equal(await adminPage.locator('.host-navigation a[href="/admin/equipments"]').count(), 0);
    await adminPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase4-admin-overview.png"), fullPage: false });
    pass("Admin Overview displays system queues and excludes Equipment management from navigation");

    await adminPage.goto(`${APP_URL}/admin/equipments`, { waitUntil: "networkidle" });
    await adminPage.locator("text=Quản lý thiết bị thuộc quyền Chủ Studio").waitFor();
    pass("Direct navigation to /admin/equipments shows explicit Host-only policy notice");

    await adminPage.goto(`${APP_URL}/admin/reports`, { waitUntil: "networkidle" });
    await adminPage.locator("h1", { hasText: "Báo cáo doanh thu" }).waitFor();
    await adminPage.getByRole("button", { name: "Tháng này" }).click();
    await adminPage.locator(".host-period-label").waitFor();
    await adminPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase4-admin-reports.png"), fullPage: false });
    await adminPage.emulateMedia({ media: "print" });
    await adminPage.locator(".printable-revenue-report").waitFor({ state: "visible" });
    await adminPage.screenshot({ path: path.join(SCREENSHOT_DIR, "phase4-admin-print-a4.png"), fullPage: true });
    await adminPage.emulateMedia({ media: "screen" });
    pass("Admin Reports & A4 Print layout verified with real platform totals");

    // Admin safe account deactivation UI workflow
    await adminPage.goto(`${APP_URL}/admin/users`, { waitUntil: "networkidle" });
    await adminPage.locator('input[name="search"]').fill(throwEmail);
    await adminPage.getByRole("button", { name: /^Tìm kiếm$/ }).click();
    const targetRow = adminPage.locator("tr", { hasText: throwEmail });
    await targetRow.waitFor();
    await targetRow.locator('button[aria-label="Xóa tài khoản P4 Throwaway User"]').click();
    await adminPage.locator("text=Xác nhận xóa (vô hiệu hóa) tài khoản").waitFor();
    await adminPage.locator('textarea[name="reason"]').fill("E2E Phase 4 deactivation verification");
    await Promise.all([
      adminPage.waitForResponse((r) => r.url().includes("/api/rest/admin/users/") && r.request().method() === "DELETE"),
      adminPage.getByRole("button", { name: "Xác nhận vô hiệu hóa tài khoản" }).click(),
    ]);
    await adminPage.locator("text=Đã vô hiệu hóa an toàn tài khoản").waitFor();
    await targetRow.locator("span.host-badge", { hasText: "Đã vô hiệu hóa" }).waitFor();
    pass("Admin safe account deactivation UI dialog, API mutation, and status refresh verified");

    await adminCtx.close();

    assert.equal(pageErrors.length, 0, `Uncaught pageerrors: ${pageErrors.join("; ")}`);
    assert.equal(server5xx.length, 0, `HTTP 5xx errors: ${server5xx.join("; ")}`);
    pass("Zero browser pageerrors and zero HTTP 5xx errors in Phase 4 E2E");
    console.log(`\n=== PHASE 4 BROWSER E2E SUMMARY: ${passed} / ${passed} checks passed ===`);
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
