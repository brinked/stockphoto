/**
 * Playwright-based page fetcher for JS-rendered content
 * Called from PHP via: node playwright-fetch.js <url>
 * Returns JSON with the rendered HTML
 */

const { chromium } = require('playwright');

async function fetchRenderedPage(url) {
    let browser = null;

    try {
        // Launch browser in headless mode
        browser = await chromium.launch({
            headless: true,
            args: [
                '--no-sandbox',
                '--disable-setuid-sandbox',
                '--disable-dev-shm-usage',
                '--disable-gpu'
            ]
        });

        const context = await browser.newContext({
            userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            viewport: { width: 1920, height: 1080 }
        });

        const page = await context.newPage();

        // Navigate to the URL with a timeout
        await page.goto(url, {
            waitUntil: 'networkidle',
            timeout: 30000
        });

        // Wait a bit for any lazy-loaded content
        await page.waitForTimeout(2000);

        // Scroll down to trigger lazy loading
        await page.evaluate(async () => {
            await new Promise((resolve) => {
                let totalHeight = 0;
                const distance = 500;
                const timer = setInterval(() => {
                    window.scrollBy(0, distance);
                    totalHeight += distance;
                    if (totalHeight >= document.body.scrollHeight || totalHeight > 5000) {
                        clearInterval(timer);
                        window.scrollTo(0, 0);
                        resolve();
                    }
                }, 100);
            });
        });

        // Wait for any content loaded after scrolling
        await page.waitForTimeout(1000);

        // Get the fully rendered HTML
        const html = await page.content();

        // Also extract product links directly from the page
        const productLinks = await page.evaluate(() => {
            const links = [];
            const anchors = document.querySelectorAll('a[href]');

            anchors.forEach(a => {
                const href = a.getAttribute('href');
                const text = a.textContent?.trim() || '';

                if (href && !href.startsWith('javascript:') && href !== '#') {
                    // Look for product-like links
                    const isProductLike =
                        href.includes('/products/') ||
                        href.includes('/product/') ||
                        href.includes('/dp/') ||
                        href.includes('/s/') ||
                        href.includes('/p/') ||
                        href.includes('/item/') ||
                        href.includes('/foods/') ||
                        // Goldbelly-style: /vendor-name/product-name (2 segments with hyphens)
                        (href.split('/').filter(Boolean).length === 2 &&
                         href.split('/').pop().includes('-') &&
                         href.split('/').pop().length > 10);

                    if (isProductLike) {
                        links.push({
                            href: href,
                            text: text.substring(0, 100),
                            isProduct: true
                        });
                    }
                }
            });

            return links.slice(0, 50); // Limit to 50 links
        });

        await browser.close();

        return {
            success: true,
            url: url,
            html: html,
            productLinks: productLinks,
            htmlLength: html.length
        };

    } catch (error) {
        if (browser) {
            await browser.close();
        }

        return {
            success: false,
            url: url,
            error: error.message
        };
    }
}

// Main execution
const url = process.argv[2];

if (!url) {
    console.log(JSON.stringify({
        success: false,
        error: 'No URL provided. Usage: node playwright-fetch.js <url>'
    }));
    process.exit(1);
}

fetchRenderedPage(url)
    .then(result => {
        console.log(JSON.stringify(result));
        process.exit(0);
    })
    .catch(error => {
        console.log(JSON.stringify({
            success: false,
            error: error.message
        }));
        process.exit(1);
    });
