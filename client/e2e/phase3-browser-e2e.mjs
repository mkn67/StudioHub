import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import { existsSync, mkdirSync } from "node:fs";
import path from "node:path";
import { chromium } from "playwright";

const APP_URL = process.env.E2E_APP_URL || "http://127.0.0.1:13000";
const DB_CONTAINER = process.env.E2E_DB_CONTAINER || "studiohub-p23-db";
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

async function assertNoHorizontalOverflow(page, label) {
  const overflow = await page.evaluate(() => {
    return document.documentElement.scrollWidth - window.innerWidth;
  });
  assert.ok(
    overflow <= 2,
    `Horizontal overflow detected on ${label}: scrollWidth - innerWidth = ${overflow}px`
  );
}

async function prepareScreenshot(page) {
  await page.evaluate(async () => {
    const h = document.body.scrollHeight;
    for (let y = 0; y <= h; y += 600) {
      window.scrollTo(0, y);
      await new Promise((r) => setTimeout(r, 80));
    }
    window.scrollTo(0, 0);
    await new Promise((r) => setTimeout(r, 150));
  });
  await page.waitForLoadState("networkidle").catch(() => {});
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
    console.log("=== STARTING PHASE 3 DISCOVERY, COMPARE, FAVORITES & RESPONSIVE E2E ===");

    // Desktop 1440x900
    const deskCtx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await deskCtx.newPage();
    page.on("pageerror", (e) => pageErrors.push(`[desktop] ${e.message}`));
    page.on("response", (r) => { if (r.status() >= 500) server5xx.push(`${r.status()} ${r.url()}`); });

    // 1. Homepage: hero, real LocationAutocomplete, zero voucher UI, recommendations
    await page.goto(`${APP_URL}/`, { waitUntil: "networkidle" });
    await page.getByRole("heading", { level: 1 }).waitFor();
    const homeBody = await page.locator("body").innerText();
    assert.ok(!/voucher/i.test(homeBody), "Homepage must not reference vouchers");
    await assertNoHorizontalOverflow(page, "home desktop 1440px");

    const locInput = page.locator("#home-district-input");
    await locInput.waitFor();
    await locInput.focus();
    await page.locator(".location-autocomplete-option").first().waitFor({ timeout: 8000 });
    pass("Homepage LocationAutocomplete loaded live backend districts");
    await page.keyboard.press("Escape");
    await page.evaluate(() => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : null));
    await prepareScreenshot(page);
    await page.screenshot({ path: path.join(SCREENSHOT_DIR, "after-home-desktop.png"), fullPage: true });
    pass("Saved after-home-desktop.png");

    // 2. Explore /rooms: inverted steppers ONLY on minArea & minCapacity + empty-search auto-recommendations
    await page.goto(`${APP_URL}/rooms`, { waitUntil: "networkidle" });
    await page.locator(".explore-room-card").first().waitFor();
    await assertNoHorizontalOverflow(page, "rooms desktop 1440px");

    // Verify inverted stepper behavior on min_area: Down increases, Up decreases!
    const minAreaInput = page.locator("#explore-min-area");
    await minAreaInput.focus();
    await minAreaInput.press("ArrowDown");
    assert.equal(await minAreaInput.inputValue(), "5", "ArrowDown on /rooms minArea must increase (0 -> 5)");
    await page.locator('[data-testid="filter-stepper-min_area"] button[data-direction="down"]').click();
    assert.equal(await minAreaInput.inputValue(), "10", "Down button on /rooms minArea must increase (5 -> 10)");
    await minAreaInput.press("ArrowUp");
    assert.equal(await minAreaInput.inputValue(), "5", "ArrowUp on /rooms minArea must decrease (10 -> 5)");
    await page.locator('[data-testid="filter-stepper-min_area"] button[data-direction="up"]').click();
    assert.equal(await minAreaInput.inputValue(), "", "Up button back to 0 clears filter cleanly");

    // Same on min_capacity
    const minCapInput = page.locator("#explore-min-capacity");
    await minCapInput.focus();
    await minCapInput.press("ArrowDown");
    assert.equal(await minCapInput.inputValue(), "1", "ArrowDown on /rooms minCapacity must increase (0 -> 1)");
    await minCapInput.press("ArrowUp");
    assert.equal(await minCapInput.inputValue(), "", "ArrowUp on /rooms minCapacity must decrease (1 -> 0)");
    pass("Verified inverted steppers strictly on /rooms minArea & minCapacity (Down increases, Up decreases)");

    // Select 2 rooms to compare directly from /rooms
    const compareBtns = page.locator('.room-action-btn:has-text("So sánh")');
    await compareBtns.nth(0).click();
    await compareBtns.nth(1).click();
    await page.locator(".compare-floating-bar").getByText("So sánh (2/4)").waitFor();
    pass("Added 2 rooms to comparison floating bar on /rooms");

    await prepareScreenshot(page);
    await page.screenshot({ path: path.join(SCREENSHOT_DIR, "after-rooms-desktop.png"), fullPage: true });
    pass("Saved after-rooms-desktop.png");

    // Empty search fallback recommendations preserving active chips & reset button
    await page.locator('input[name="keyword"]').fill("khongton_taiphong_e2e_999");
    await page.getByRole("button", { name: "Tìm phòng" }).click();
    await page.locator('[data-testid="explore-empty-recommendations"]').waitFor({ timeout: 10000 });
    await page.locator('[data-testid="explore-empty-recommendations"] .room-listing-card').first().waitFor({ timeout: 10000 });
    await page.getByRole("button", { name: "Xóa bộ lọc" }).first().waitFor();
    await page.locator(".active-filter-chips").waitFor();
    pass("Empty search preserved active filter chips & rendered automatic fallback recommendations");

    await page.getByRole("button", { name: "Xóa bộ lọc" }).first().click();
    await page.locator(".explore-room-card").first().waitFor();

    // 3. Navigate to /compare via floating bar CTA
    await page.locator(".compare-floating-bar a.btn").click();
    await page.waitForURL(/\/compare\?ids=/);
    await page.locator(".compare-table").waitFor();
    await assertNoHorizontalOverflow(page, "compare desktop 1440px");
    await prepareScreenshot(page);
    await page.screenshot({ path: path.join(SCREENSHOT_DIR, "after-compare-desktop.png"), fullPage: true });
    pass("Verified /compare side-by-side table and saved after-compare-desktop.png");

    // 4. Customer login -> toggle favorite -> verify persistence across reload -> /favorites
    await loginInBrowser(page, "customer@studio.local", "password123");
    await page.goto(`${APP_URL}/rooms`, { waitUntil: "networkidle" });
    const firstFavBtn = page.locator('.room-action-btn[aria-label*="Lưu "], .room-action-btn[aria-label*="Bỏ lưu "]').first();
    const initialPressed = await firstFavBtn.getAttribute("aria-pressed");
    if (initialPressed !== "true") {
      await Promise.all([
        page.waitForResponse((r) => r.url().includes("/api/rest/customer/favorites/") && r.status() < 400),
        firstFavBtn.click(),
      ]);
    }
    await page.reload({ waitUntil: "networkidle" });
    const afterReloadPressed = await page.locator('.room-action-btn[aria-label*="Bỏ lưu "]').first().getAttribute("aria-pressed");
    assert.equal(afterReloadPressed, "true", "Favorite state must persist across reload");
    pass("Customer favorite persisted cleanly across page reload");

    await page.goto(`${APP_URL}/favorites`, { waitUntil: "networkidle" });
    await page.getByRole("heading", { name: /Phòng đã lưu/ }).waitFor();
    await assertNoHorizontalOverflow(page, "favorites desktop 1440px");
    await prepareScreenshot(page);
    await page.screenshot({ path: path.join(SCREENSHOT_DIR, "after-favorites-desktop.png"), fullPage: true });
    pass("Verified /favorites page and saved after-favorites-desktop.png");

    // 5. Responsive overflow sweep: Tablet 768px & Mobile 390px & 375px + screenshots
    for (const vp of [
      { width: 768, height: 1024, label: "tablet 768px" },
      { width: 390, height: 844, label: "mobile 390px" },
      { width: 375, height: 812, label: "mobile 375px" },
    ]) {
      const mCtx = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
      const mPage = await mCtx.newPage();
      mPage.on("pageerror", (e) => pageErrors.push(`[${vp.label}] ${e.message}`));
      await mPage.goto(`${APP_URL}/`, { waitUntil: "networkidle" });
      await assertNoHorizontalOverflow(mPage, `home ${vp.label}`);
      if (vp.width === 390) {
        await prepareScreenshot(mPage);
        await mPage.screenshot({ path: path.join(SCREENSHOT_DIR, "after-home-mobile.png"), fullPage: true });
      }
      await mPage.goto(`${APP_URL}/rooms`, { waitUntil: "networkidle" });
      await assertNoHorizontalOverflow(mPage, `rooms ${vp.label}`);
      if (vp.width === 390) {
        await prepareScreenshot(mPage);
        await mPage.screenshot({ path: path.join(SCREENSHOT_DIR, "after-rooms-mobile.png"), fullPage: true });
      }
      await mPage.goto(`${APP_URL}/compare`, { waitUntil: "networkidle" });
      await assertNoHorizontalOverflow(mPage, `compare ${vp.label}`);
      await mCtx.close();
      pass(`Zero horizontal overflow verified across /, /rooms, /compare at ${vp.label}`);
    }

    assert.equal(pageErrors.length, 0, `Page errors: ${JSON.stringify(pageErrors)}`);
    assert.equal(server5xx.length, 0, `HTTP 5xx errors: ${JSON.stringify(server5xx)}`);
    pass("Zero browser pageerrors and zero HTTP 5xx errors across desktop, tablet, and mobile");

    await deskCtx.close();
    console.log(`\n=== PHASE 3 BROWSER E2E SUMMARY: ${passed} / ${passed} checks passed ===`);
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error("\n[FAIL] Phase 3 Browser E2E Error:", err);
  process.exit(1);
});
