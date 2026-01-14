const axios = require('axios');
const cheerio = require('cheerio');
const { URL } = require('url');
const { chromium } = require('playwright');

/**
 * Scrapes an article URL and extracts all images with metadata
 */
class ArticleScraper {
  constructor(url) {
    this.url = url;
    this.baseUrl = new URL(url).origin;
  }

  /**
   * Main method to scrape article and extract images
   */
  async scrape() {
    try {
      const fetchResult = await this.fetchPage();
      const { html, extractedImages } = fetchResult;
      const $ = cheerio.load(html);
      const articleData = this.extractArticleInfo($);

      // Use Playwright-extracted images if available, otherwise fall back to Cheerio
      let images;
      if (extractedImages && extractedImages.length > 0) {
        console.log(`Using ${extractedImages.length} Playwright-extracted images`);
        images = this.processPlaywrightImages(extractedImages);
      } else {
        console.log('Falling back to Cheerio image extraction');
        images = this.extractImages($);
      }

      return {
        success: true,
        url: this.url,
        article: articleData,
        images: images,
        totalImages: images.length
      };
    } catch (error) {
      return {
        success: false,
        url: this.url,
        error: error.message
      };
    }
  }

  /**
   * Process images extracted directly from Playwright
   */
  processPlaywrightImages(extractedImages) {
    const images = [];
    const seenUrls = new Set();

    extractedImages.forEach((img, index) => {
      // Get best source - prefer srcset high-res if available
      let src = img.src;
      if (img.srcset) {
        // Parse srcset and get highest resolution
        const srcsetParts = img.srcset.split(',').map(s => s.trim().split(/\s+/));
        if (srcsetParts.length > 0) {
          // Get last (usually highest res) or first valid URL
          const bestSrc = srcsetParts[srcsetParts.length - 1][0] || srcsetParts[0][0];
          if (bestSrc && !bestSrc.startsWith('data:')) {
            src = bestSrc;
          }
        }
      }

      if (!src || src.startsWith('data:') || src.startsWith('blob:')) {
        return;
      }

      const absoluteUrl = this.resolveUrl(src);
      if (!absoluteUrl || seenUrls.has(absoluteUrl)) {
        return;
      }

      // Skip small images (likely icons/tracking pixels)
      if ((img.width > 0 && img.width < 50) || (img.height > 0 && img.height < 50)) {
        return;
      }

      if (this.shouldSkipUrl(absoluteUrl)) {
        return;
      }

      seenUrls.add(absoluteUrl);

      images.push({
        id: `img-${index}`,
        url: absoluteUrl,
        alt: img.alt || '',
        title: '',
        filename: this.extractFilename(absoluteUrl),
        width: img.width || null,
        height: img.height || null,
        classes: img.className || '',
        context: ''
      });
    });

    return images;
  }

  /**
   * Fetch the page HTML using Playwright (headless browser)
   */
  async fetchPage() {
    let browser = null;
    try {
      browser = await chromium.launch({
        headless: true,
        args: [
          '--no-sandbox',
          '--disable-setuid-sandbox',
          '--disable-dev-shm-usage',
          '--disable-gpu',
          '--disable-blink-features=AutomationControlled'
        ]
      });

      const context = await browser.newContext({
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36',
        viewport: { width: 1920, height: 1080 },
        locale: 'en-US',
        timezoneId: 'America/New_York'
      });

      const page = await context.newPage();

      // Remove webdriver detection
      await page.addInitScript(() => {
        Object.defineProperty(navigator, 'webdriver', { get: () => false });
      });

      console.log(`Navigating to: ${this.url}`);

      await page.goto(this.url, {
        waitUntil: 'networkidle',
        timeout: 45000
      });

      // Wait for page to fully load after network is idle
      await page.waitForTimeout(2000);

      // Try to wait for images to appear
      try {
        await page.waitForSelector('img', { timeout: 5000 });
      } catch (e) {
        console.log('No img tags found after waiting');
      }

      // Scroll to trigger lazy-loaded images
      console.log('Scrolling page to load lazy images...');
      await page.evaluate(async () => {
        await new Promise((resolve) => {
          let totalHeight = 0;
          const distance = 300;
          const timer = setInterval(() => {
            window.scrollBy(0, distance);
            totalHeight += distance;
            if (totalHeight >= document.body.scrollHeight || totalHeight > 8000) {
              clearInterval(timer);
              window.scrollTo(0, 0);
              resolve();
            }
          }, 150);
        });
      });

      // Wait for lazy images to load after scrolling
      await page.waitForTimeout(2000);

      // Extract images directly from Playwright before getting HTML
      // This ensures we capture dynamically loaded images
      const extractedImages = await page.evaluate(() => {
        const imgs = [];
        document.querySelectorAll('img').forEach((img, index) => {
          // Get all possible image sources
          const src = img.src ||
                     img.getAttribute('data-src') ||
                     img.getAttribute('data-lazy-src') ||
                     img.getAttribute('data-original') ||
                     img.currentSrc ||
                     '';

          // Also check srcset for high-res images
          const srcset = img.srcset || img.getAttribute('data-srcset') || '';

          if (src || srcset) {
            imgs.push({
              src: src,
              srcset: srcset,
              alt: img.alt || '',
              width: img.naturalWidth || img.width || 0,
              height: img.naturalHeight || img.height || 0,
              className: img.className || ''
            });
          }
        });
        return imgs;
      });

      console.log(`Playwright extracted ${extractedImages.length} images directly from DOM`);

      // Log first few images for debugging
      extractedImages.slice(0, 5).forEach((img, i) => {
        console.log(`  Image ${i}: ${img.src?.substring(0, 100)}...`);
      });

      const html = await page.content();
      console.log(`HTML length: ${html.length} characters`);

      await browser.close();

      // Return both HTML and extracted images
      return { html, extractedImages };
    } catch (error) {
      console.error(`Playwright error: ${error.message}`);
      if (browser) {
        await browser.close();
      }
      throw error;
    }
  }

  /**
   * Extract basic article information
   */
  extractArticleInfo($) {
    return {
      title: $('title').text().trim() ||
             $('meta[property="og:title"]').attr('content') ||
             $('h1').first().text().trim() ||
             'Unknown Title',
      description: $('meta[name="description"]').attr('content') ||
                   $('meta[property="og:description"]').attr('content') || '',
      author: $('meta[name="author"]').attr('content') ||
              $('[rel="author"]').text().trim() || '',
      publishDate: $('meta[property="article:published_time"]').attr('content') ||
                   $('time[datetime]').attr('datetime') || ''
    };
  }

  /**
   * Extract all images from the article
   */
  extractImages($) {
    const images = [];
    const seenUrls = new Set();

    console.log(`Found ${$('img').length} img tags on page`);

    // Extract from <img> tags
    $('img').each((index, element) => {
      const img = $(element);
      // Check multiple possible source attributes for lazy-loaded images
      const src = img.attr('src') ||
                  img.attr('data-src') ||
                  img.attr('data-lazy-src') ||
                  img.attr('data-original') ||
                  img.attr('data-lazy') ||
                  img.attr('loading') && img.attr('src');

      if (!src) {
        console.log(`Skipping img ${index}: no src found`);
        return;
      }

      const absoluteUrl = this.resolveUrl(src);
      if (!absoluteUrl) {
        console.log(`Skipping img ${index}: could not resolve URL: ${src}`);
        return;
      }
      if (seenUrls.has(absoluteUrl)) {
        console.log(`Skipping img ${index}: duplicate URL`);
        return;
      }
      if (this.shouldSkipImage(absoluteUrl, img)) {
        console.log(`Skipping img ${index}: filtered by shouldSkipImage: ${absoluteUrl}`);
        return;
      }

      seenUrls.add(absoluteUrl);

      images.push({
        id: `img-${index}`,
        url: absoluteUrl,
        alt: img.attr('alt') || '',
        title: img.attr('title') || '',
        filename: this.extractFilename(absoluteUrl),
        width: img.attr('width') || null,
        height: img.attr('height') || null,
        classes: img.attr('class') || '',
        context: this.getImageContext($, element)
      });
    });

    // Extract from <picture> sources
    $('picture source').each((index, element) => {
      const srcset = $(element).attr('srcset');
      if (srcset) {
        const urls = this.parseSrcset(srcset);
        urls.forEach(url => {
          const absoluteUrl = this.resolveUrl(url);
          if (absoluteUrl && !seenUrls.has(absoluteUrl) && !this.shouldSkipUrl(absoluteUrl)) {
            seenUrls.add(absoluteUrl);
          }
        });
      }
    });

    // Extract from CSS background images in style attributes
    $('[style*="background"]').each((index, element) => {
      const style = $(element).attr('style');
      const urlMatch = style.match(/url\(['"]?([^'")\s]+)['"]?\)/);
      if (urlMatch) {
        const absoluteUrl = this.resolveUrl(urlMatch[1]);
        if (absoluteUrl && !seenUrls.has(absoluteUrl) && !this.shouldSkipUrl(absoluteUrl)) {
          seenUrls.add(absoluteUrl);
          images.push({
            id: `bg-${index}`,
            url: absoluteUrl,
            alt: '',
            title: '',
            filename: this.extractFilename(absoluteUrl),
            width: null,
            height: null,
            classes: $(element).attr('class') || '',
            context: 'background-image',
            isBackground: true
          });
        }
      }
    });

    return images;
  }

  /**
   * Resolve relative URLs to absolute
   */
  resolveUrl(src) {
    if (!src) return null;

    // Skip data URIs and invalid URLs
    if (src.startsWith('data:')) return null;
    if (src.startsWith('blob:')) return null;

    try {
      // Handle protocol-relative URLs
      if (src.startsWith('//')) {
        return 'https:' + src;
      }

      // Handle relative URLs
      if (!src.startsWith('http')) {
        return new URL(src, this.url).href;
      }

      return src;
    } catch (e) {
      return null;
    }
  }

  /**
   * Extract filename from URL
   */
  extractFilename(url) {
    try {
      const pathname = new URL(url).pathname;
      const filename = pathname.split('/').pop();
      return decodeURIComponent(filename) || 'unknown';
    } catch (e) {
      return 'unknown';
    }
  }

  /**
   * Parse srcset attribute to extract URLs
   */
  parseSrcset(srcset) {
    return srcset.split(',')
      .map(entry => entry.trim().split(/\s+/)[0])
      .filter(url => url);
  }

  /**
   * Get surrounding context for an image
   */
  getImageContext($, element) {
    const parent = $(element).parent();
    const caption = parent.find('figcaption').text().trim() ||
                    parent.siblings('figcaption').text().trim() ||
                    $(element).next('span, p, div').text().trim().substring(0, 200);
    return caption || '';
  }

  /**
   * Check if image should be skipped (icons, tracking pixels, etc.)
   */
  shouldSkipImage(url, img) {
    // Skip tiny images (likely icons or tracking pixels)
    const width = parseInt(img.attr('width')) || 0;
    const height = parseInt(img.attr('height')) || 0;
    if ((width > 0 && width < 50) || (height > 0 && height < 50)) {
      return true;
    }

    return this.shouldSkipUrl(url);
  }

  /**
   * Check if URL should be skipped based on patterns
   */
  shouldSkipUrl(url) {
    const skipPatterns = [
      /favicon\.ico/i,
      /\/icon[-_]?[0-9]*\./i,  // icon.png, icon-32.png, etc.
      /sprite/i,
      /tracking/i,
      /pixel\.gif/i,
      /analytics/i,
      /\/1x1\./i,
      /spacer\./i,
      /blank\./i,
      /facebook\.com/i,
      /twitter\.com/i,
      /linkedin\.com/i,
      /google\.com\/.*\/ads/i,
      /doubleclick/i,
      /gravatar\.com/i
    ];

    return skipPatterns.some(pattern => pattern.test(url));
  }
}

/**
 * Download an image and return as buffer
 * Uses Playwright for sites that block direct requests
 */
async function downloadImage(url) {
  // First try with axios (faster)
  try {
    const response = await axios.get(url, {
      responseType: 'arraybuffer',
      headers: {
        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36',
        'Accept': 'image/webp,image/apng,image/*,*/*;q=0.8',
        'Referer': new URL(url).origin
      },
      timeout: 30000,
      maxContentLength: 50 * 1024 * 1024 // 50MB max
    });

    return {
      success: true,
      buffer: Buffer.from(response.data),
      contentType: response.headers['content-type'],
      contentLength: response.headers['content-length']
    };
  } catch (axiosError) {
    console.log(`Axios download failed (${axiosError.message}), trying Playwright...`);

    // Fall back to Playwright for blocked requests
    let browser = null;
    try {
      browser = await chromium.launch({
        headless: true,
        args: ['--no-sandbox', '--disable-setuid-sandbox']
      });

      const context = await browser.newContext({
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36'
      });

      const page = await context.newPage();

      // Navigate to the image URL and get the response
      const response = await page.goto(url, { timeout: 30000 });
      const buffer = await response.body();
      const contentType = response.headers()['content-type'];

      await browser.close();

      return {
        success: true,
        buffer: buffer,
        contentType: contentType,
        contentLength: buffer.length
      };
    } catch (playwrightError) {
      if (browser) await browser.close();
      return {
        success: false,
        error: `Axios: ${axiosError.message}, Playwright: ${playwrightError.message}`
      };
    }
  }
}

module.exports = {
  ArticleScraper,
  downloadImage
};
