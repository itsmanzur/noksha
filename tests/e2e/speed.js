// How fast landing pages load on a slow phone connection.
//
//   node speed.js <url> [<url> ...]
//
// Each page loads three times in a fresh mobile browser (375 px wide), on
// Chrome's "Fast 3G" (562 ms round trip, 1.44 Mbit/s down) with the CPU slowed
// four times, like a cheap Android phone. It prints the median of each figure
// and, from the first load, every file the page fetched with its size.
//
// The time to the first byte is the server's (a local site is slow); the other
// times also count from the start, so read them together with it.
// Set BPR_E2E_PORT like for the tests when the host name does not resolve.
const { chromium } = require('playwright');

const RUNS = 3;
const NETWORK = { offline: false, latency: 562.5, downloadThroughput: (1.44 * 1024 * 1024) / 8, uploadThroughput: (675 * 1024) / 8 };
const host = process.env.BPR_E2E_HOST || 'test.local';
const port = process.env.BPR_E2E_PORT || '';
const args = port ? [`--host-resolver-rules=MAP ${host} 127.0.0.1:${port}`] : [];

const kb = (bytes) => (bytes / 1024).toFixed(1) + ' KB';
const ms = (value) => (value == null ? '-' : Math.round(value) + ' ms');
const median = (values) => {
  const list = values.filter((v) => v != null).sort((a, b) => a - b);
  return list.length ? list[Math.floor(list.length / 2)] : null;
};

async function once(browser, url) {
  const context = await browser.newContext({
    viewport: { width: 375, height: 740 },
    deviceScaleFactor: 2,
    isMobile: true,
    hasTouch: true,
    userAgent: 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36',
  });
  const page = await context.newPage();
  const cdp = await context.newCDPSession(page);
  await cdp.send('Network.enable');
  await cdp.send('Network.setCacheDisabled', { cacheDisabled: true });
  await cdp.send('Network.emulateNetworkConditions', NETWORK);
  await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });

  const files = new Map();
  cdp.on('Network.responseReceived', (e) => {
    files.set(e.requestId, { url: e.response.url, type: e.type, bytes: 0, status: e.response.status });
  });
  cdp.on('Network.loadingFinished', (e) => {
    const file = files.get(e.requestId);
    if (file) {
      file.bytes = e.encodedDataLength;
    }
  });

  await page.addInitScript(() => {
    window.__bprLcp = null;
    new PerformanceObserver((list) => {
      const entries = list.getEntries();
      window.__bprLcp = entries[entries.length - 1].startTime;
    }).observe({ type: 'largest-contentful-paint', buffered: true });
    window.__bprShift = 0;
    new PerformanceObserver((list) => {
      for (const entry of list.getEntries()) {
        if (!entry.hadRecentInput) {
          window.__bprShift += entry.value;
        }
      }
    }).observe({ type: 'layout-shift', buffered: true });
  });

  await page.goto(url, { waitUntil: 'load', timeout: 180000 });
  await page.waitForTimeout(1500);
  const timing = await page.evaluate(() => {
    const nav = performance.getEntriesByType('navigation')[0];
    const paint = performance.getEntriesByName('first-contentful-paint')[0];
    return {
      ttfb: nav.responseStart,
      fcp: paint ? paint.startTime : null,
      lcp: window.__bprLcp,
      domReady: nav.domContentLoadedEventEnd,
      load: nav.loadEventEnd,
      shift: window.__bprShift,
      html: nav.encodedBodySize,
    };
  });
  await context.close();
  return { timing, files: [...files.values()] };
}

(async () => {
  const urls = process.argv.slice(2);
  if (!urls.length) {
    console.log('Usage: node speed.js <url> [<url> ...]');
    process.exit(1);
  }
  const browser = await chromium.launch({ args });
  for (const url of urls) {
    const runs = [];
    for (let i = 0; i < RUNS; i++) {
      runs.push(await once(browser, url));
    }
    const pick = (key) => median(runs.map((run) => run.timing[key]));
    const files = runs[0].files;
    const total = files.reduce((sum, file) => sum + file.bytes, 0);
    const byType = {};
    for (const file of files) {
      byType[file.type] = (byType[file.type] || 0) + file.bytes;
    }
    console.log(`\n${url}`);
    console.log(`  first byte ${ms(pick('ttfb'))} · first paint ${ms(pick('fcp'))} · largest paint ${ms(pick('lcp'))} · ready ${ms(pick('domReady'))} · loaded ${ms(pick('load'))}`);
    console.log(`  largest paint after the first byte: ${ms(pick('lcp') - pick('ttfb'))} · layout shift ${pick('shift').toFixed(3)}`);
    console.log(`  ${files.length} files, ${kb(total)} sent: ` + Object.entries(byType).sort((a, b) => b[1] - a[1]).map(([type, bytes]) => `${type} ${kb(bytes)}`).join(', '));
    for (const file of [...files].sort((a, b) => b.bytes - a.bytes)) {
      console.log(`    ${kb(file.bytes).padStart(9)}  ${file.type.padEnd(10)} ${file.url.length > 110 ? file.url.slice(0, 107) + '...' : file.url}`);
    }
  }
  await browser.close();
})();
