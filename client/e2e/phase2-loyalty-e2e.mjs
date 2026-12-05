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

    // 1. Host 1 creates returning-customer policy at /host/loyalty (and verify zero voucher UI)
    const host1Ctx = await browser.newContext();
    const host1Page = await host1Ctx.newPage();
    host1Page.on("pageerror", (e) => pageErrors.push(e.message));
    host1Page.on("response", (r) => { if (r.status() >= 500) server5xx.push(`${r.status()} ${r.url()}`); });
    await loginInBrowser(host1Page, "host1@studio.local", "password123");

    await host1Page.goto(`${APP_URL}/host/loyalty`, { waitUntil: "networkidle" });
    await host1Page.getByRole("heading", { name: "Ưu đãi khách quen" }).waitFor();
    const hostBody = await host1Page.locator("body").innerText();
    assert.ok(!/voucher/i.test(hostBody), "Host loyalty page must be strictly voucher-free");

    const policyName = `Khách quen E2E ${Date.now()}`;
    await host1Page.locator('input[placeholder*="Ưu đãi khách quay lại"]').fill(policyName);
    await Promise.all([
      host1Page.waitForResponse((r) => r.url().includes("/api/rest/host/loyalty-policies") && r.status() === 201),
      host1Page.getByRole("button", { name: "Lưu chính sách khách quen" }).click(),
    ]);
    await host1Page.getByText(policyName).waitFor();
    pass("Host 1 created returning-customer loyalty policy with zero voucher UI");

    // Host 2 isolation check on /host/loyalty
    const host2Ctx = await browser.newContext();
    const host2Page = await host2Ctx.newPage();
    host2Page.on("pageerror", (e) => pageErrors.push(e.message));
    await loginInBrowser(host2Page, "host2@studio.local", "password123");
    await host2Page.goto(`${APP_URL}/host/loyalty`, { waitUntil: "networkidle" });
    const h2Body = await host2Page.locator("body").innerText();
    assert.ok(!h2Body.includes(policyName), "Host 2 must not see Host 1 returning-customer policy");
    pass("Host 2 /host/loyalty is strictly isolated from Host 1 policies");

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
    await custPage.getByRole("heading", { name: "Ưu đãi thành viên & Khách quen" }).waitFor();
    const bookingBody = await custPage.locator("body").innerText();
    assert.ok(!/Nhập mã|voucher/i.test(bookingBody), "Booking wizard must have zero voucher inputs");
    await custPage.getByRole("button", { name: "Không dùng ưu đãi" }).waitFor();
    pass("Booking wizard exposes single-benefit loyalty selector and zero voucher inputs");

    // 3. Admin loyalty overview (/admin/loyalty)
    const adminCtx = await browser.newContext();
    const adminPage = await adminCtx.newPage();
    adminPage.on("pageerror", (e) => pageErrors.push(e.message));
    await loginInBrowser(adminPage, "admin@studio.local", "password123");
    await adminPage.goto(`${APP_URL}/admin/loyalty`, { waitUntil: "networkidle" });
    await adminPage.getByRole("heading", { name: "Hạng thành viên & Tích điểm" }).waitFor();
    await adminPage.getByText("Cấu hình quy đổi điểm").waitFor();
    const adminBody = await adminPage.locator("body").innerText();
    assert.ok(!/voucher/i.test(adminBody), "Admin loyalty page must have zero voucher management UI");
    pass("Admin /admin/loyalty renders membership tiers & point settings cleanly without vouchers");

    assert.equal(pageErrors.length, 0, `Page errors: ${JSON.stringify(pageErrors)}`);
    assert.equal(server5xx.length, 0, `HTTP 5xx errors: ${JSON.stringify(server5xx)}`);
    pass("Zero browser pageerrors and zero HTTP 5xx errors");

    await host1Ctx.close();
    await host2Ctx.close();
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
