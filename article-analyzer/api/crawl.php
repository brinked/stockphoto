<?php
/**
 * Crawl API - Page fetching and metrics extraction
 *
 * This file can be:
 * 1. Called directly as an API endpoint (POST with URL)
 * 2. Included by other files (audit.php) to use its functions
 */

// Prevent duplicate function definitions when included
if (!defined('CRAWL_FUNCTIONS_LOADED')) {
    define('CRAWL_FUNCTIONS_LOADED', true);
}

// Only set headers and process request if called directly (not included)
$isDirectCall = basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'crawl.php';

if ($isDirectCall) {
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        exit(0);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $url = $input['url'] ?? '';

    if (empty($url)) {
        http_response_code(400);
        echo json_encode(['error' => 'URL is required']);
        exit;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid URL format']);
        exit;
    }

    try {
    // Fetch the page content
    $html = fetchUrl($url);

    // Store raw HTML for direct regex searches (more reliable for some elements)
    $rawHtml = $html;

    // Parse the HTML - don't modify it, just load directly
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    libxml_use_internal_errors(true);
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    // Extract main content
    $content = extractMainContent($dom, $xpath);

    // Calculate metrics - pass raw HTML for direct searches
    $metrics = calculateMetrics($dom, $xpath, $content, $url, $rawHtml);

    // Debug: Add raw detection info to help troubleshoot
    $debugInfo = [];
    $debugInfo['rawHtmlLength'] = strlen($rawHtml);

    // Check if rawHtml has the data we're looking for
    if (preg_match('/ld\+json/i', $rawHtml)) {
        $debugInfo['hasJsonLdTag'] = true;
        // Try to count how many
        preg_match_all('/ld\+json/i', $rawHtml, $ldMatches);
        $debugInfo['jsonLdCount'] = count($ldMatches[0]);
    }
    if (preg_match('/article:published_time/i', $rawHtml)) {
        $debugInfo['hasPublishedTimeMeta'] = true;
    }
    if (preg_match('/datePublished/i', $rawHtml)) {
        $debugInfo['hasDatePublished'] = true;
        // Extract the value - show context around datePublished
        if (preg_match('/"datePublished"\s*:\s*"([^"]+)"/i', $rawHtml, $dateMatch)) {
            $debugInfo['datePublishedValue'] = $dateMatch[1];
        } else {
            // Show 100 chars around datePublished for debugging
            $pos = stripos($rawHtml, 'datePublished');
            if ($pos !== false) {
                $start = max(0, $pos - 20);
                $debugInfo['datePublishedContext'] = substr($rawHtml, $start, 150);
            }
        }
    }
    if (preg_match('/og:title/i', $rawHtml)) {
        $debugInfo['hasOgTags'] = true;
    }
    if (preg_match('/twitter:card/i', $rawHtml)) {
        $debugInfo['hasTwitterTags'] = true;
    }

    // Also show what was actually extracted
    $debugInfo['extractedPublishDate'] = $metrics['publishDate'] ?? null;
    $debugInfo['extractedHasDate'] = $metrics['hasDate'] ?? false;

    $metrics['_debug'] = $debugInfo;

    // Generate screenshot (using a free screenshot API)
    $screenshot = getScreenshot($url);

    echo json_encode([
        'success' => true,
        'url' => $url,
        'content' => $content,
        'metrics' => $metrics,
        'screenshot' => $screenshot,
        '_version' => '2.8-improved-author-comments-detection' // Debug: version to verify code is updated
    ]);

} catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
} // End of $isDirectCall block

/**
 * Fetch URL with error handling - returns array with success/error status
 * Used by audit.php for multi-page crawling
 */
function fetchUrlSafe($url, $maxRetries = 3) {
    $retryDelay = 2; // Start with 2 seconds
    $lastError = '';

    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        try {
            $html = fetchUrl($url);
            return ['success' => true, 'html' => $html];
        } catch (Exception $e) {
            $lastError = $e->getMessage();

            // Check if it's a rate limiting error (429) or server overload (503)
            $isRetryable = strpos($lastError, 'Too many requests') !== false ||
                           strpos($lastError, '429') !== false ||
                           strpos($lastError, 'Service unavailable') !== false ||
                           strpos($lastError, '503') !== false ||
                           strpos($lastError, 'Bad gateway') !== false ||
                           strpos($lastError, '502') !== false ||
                           strpos($lastError, 'Connection error') !== false ||
                           strpos($lastError, 'Could not connect') !== false;

            if ($isRetryable && $attempt < $maxRetries) {
                // Exponential backoff: 2s, 4s, 8s...
                sleep($retryDelay);
                $retryDelay *= 2;
                continue;
            }

            // Not retryable or max retries reached
            return ['success' => false, 'error' => $lastError];
        }
    }

    return ['success' => false, 'error' => $lastError];
}

/**
 * Fetch URL using Playwright for JS-rendered content
 * Falls back to regular fetch if Playwright is not available
 *
 * @param string $url URL to fetch
 * @return array ['success' => bool, 'html' => string, 'productLinks' => array, 'source' => 'playwright'|'curl']
 */
function fetchUrlWithPlaywright($url) {
    $scriptPath = __DIR__ . '/playwright-fetch.js';

    // Check if Node.js and the script are available
    if (!file_exists($scriptPath)) {
        // Fallback to regular fetch
        return fetchUrlSafe($url);
    }

    // Try to find Node.js
    $nodePath = 'node'; // Default, assumes node is in PATH

    // On Windows, check common locations
    if (PHP_OS_FAMILY === 'Windows') {
        $possiblePaths = [
            'C:\\Program Files\\nodejs\\node.exe',
            'C:\\Program Files (x86)\\nodejs\\node.exe',
            getenv('APPDATA') . '\\npm\\node.exe',
            'node.exe'
        ];
        foreach ($possiblePaths as $path) {
            if (file_exists($path) || $path === 'node.exe') {
                $nodePath = $path;
                break;
            }
        }
    }

    // Execute the Playwright script
    $escapedUrl = escapeshellarg($url);
    $escapedScript = escapeshellarg($scriptPath);
    $command = "$nodePath $escapedScript $escapedUrl 2>&1";

    $output = [];
    $returnCode = 0;
    exec($command, $output, $returnCode);

    $jsonOutput = implode("\n", $output);

    // Try to parse the JSON output
    $result = json_decode($jsonOutput, true);

    if ($result === null || !isset($result['success'])) {
        // Playwright failed, try regular fetch
        $regularResult = fetchUrlSafe($url);
        $regularResult['source'] = 'curl_fallback';
        return $regularResult;
    }

    if ($result['success']) {
        return [
            'success' => true,
            'html' => $result['html'] ?? '',
            'productLinks' => $result['productLinks'] ?? [],
            'source' => 'playwright'
        ];
    } else {
        // Playwright returned an error, try regular fetch
        $regularResult = fetchUrlSafe($url);
        $regularResult['source'] = 'curl_fallback';
        $regularResult['playwrightError'] = $result['error'] ?? 'Unknown error';
        return $regularResult;
    }
}

/**
 * Check if Playwright is installed and available
 */
function isPlaywrightAvailable() {
    static $available = null;

    if ($available !== null) {
        return $available;
    }

    $scriptPath = __DIR__ . '/playwright-fetch.js';
    $packagePath = __DIR__ . '/node_modules/playwright';

    $available = file_exists($scriptPath) && is_dir($packagePath);
    return $available;
}

/**
 * ScrapingBee API Configuration
 * Get your API key from https://www.scrapingbee.com/
 */
define('SCRAPINGBEE_API_KEY', 'O4IATZ1CSXY383LDDSOVVEE8YHZPCHDYOC827C54AKH7BF4XVNPK6IXCYL3GCAGZ2XZAK5HOBIJRVBFC');

/**
 * Check if ScrapingBee is configured and available
 */
function isScrapingBeeAvailable() {
    return defined('SCRAPINGBEE_API_KEY') && !empty(SCRAPINGBEE_API_KEY) && SCRAPINGBEE_API_KEY !== 'YOUR_API_KEY_HERE';
}

/**
 * Fetch URL using ScrapingBee API for JS-rendered content
 * This is useful for sites that heavily rely on JavaScript rendering
 *
 * @param string $url URL to fetch
 * @param bool $renderJs Whether to render JavaScript (uses more credits)
 * @return array ['success' => bool, 'html' => string, 'source' => 'scrapingbee']
 */
function fetchUrlWithScrapingBee($url, $renderJs = true) {
    if (!isScrapingBeeAvailable()) {
        return [
            'success' => false,
            'error' => 'ScrapingBee API key not configured',
            'source' => 'scrapingbee'
        ];
    }

    $apiKey = SCRAPINGBEE_API_KEY;

    // Build ScrapingBee API URL
    // Note: premium_proxy uses 10-25 credits per request vs 1 credit for standard
    // stealth_proxy uses 75 credits but is best for heavily protected sites
    $params = [
        'api_key' => $apiKey,
        'url' => $url,
        'render_js' => $renderJs ? 'true' : 'false',
        'premium_proxy' => 'true', // Required for sites with bot protection like Goldbelly
        'stealth_proxy' => 'true', // Best chance of bypassing protection (uses more credits)
        'country_code' => 'us',
        'wait' => '5000', // Wait 5 seconds for JS to render
        'wait_browser' => 'networkidle2', // Wait for network activity to settle
        'block_ads' => 'true', // Block ads to speed up loading
        'block_resources' => 'false', // Keep resources for proper rendering
    ];

    $apiUrl = 'https://app.scrapingbee.com/api/v1/?' . http_build_query($params);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $apiUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => [
            'Accept: text/html',
        ]
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        return [
            'success' => false,
            'error' => 'cURL error: ' . $error,
            'source' => 'scrapingbee'
        ];
    }

    if ($httpCode !== 200) {
        // ScrapingBee returns error details in response
        $errorMsg = "HTTP $httpCode";
        if ($httpCode === 500) {
            $errorMsg = 'ScrapingBee: Target website blocked request';
        } elseif ($httpCode === 401) {
            $errorMsg = 'ScrapingBee: Invalid API key';
        } elseif ($httpCode === 402) {
            $errorMsg = 'ScrapingBee: Out of credits';
        } elseif ($httpCode === 422) {
            $errorMsg = 'ScrapingBee: Invalid parameters';
        }

        return [
            'success' => false,
            'error' => $errorMsg,
            'httpCode' => $httpCode,
            'source' => 'scrapingbee'
        ];
    }

    if (empty($response)) {
        return [
            'success' => false,
            'error' => 'Empty response from ScrapingBee',
            'source' => 'scrapingbee'
        ];
    }

    // Extract product links from the rendered HTML
    $productLinks = extractProductLinksFromHtml($response, $url);

    return [
        'success' => true,
        'html' => $response,
        'productLinks' => $productLinks,
        'htmlLength' => strlen($response),
        'source' => 'scrapingbee'
    ];
}

/**
 * Extract product links from HTML content
 * Used by ScrapingBee response processing
 */
function extractProductLinksFromHtml($html, $baseUrl) {
    $links = [];
    $parsedBase = parse_url($baseUrl);
    $baseHost = ($parsedBase['scheme'] ?? 'https') . '://' . ($parsedBase['host'] ?? '');
    $baseDomain = $parsedBase['host'] ?? '';

    // Product URL patterns to look for
    $patterns = [
        '#href=["\']([^"\']*?/products/[^"\']+)["\']#i',
        '#href=["\']([^"\']*?/product/[^"\']+)["\']#i',
        '#href=["\']([^"\']*?/p/[^"\']+)["\']#i',
        '#href=["\']([^"\']*?/s/[^"\']+)["\']#i',
        '#href=["\']([^"\']*?/dp/[^"\']+)["\']#i',
        '#href=["\']([^"\']*?/item/[^"\']+)["\']#i',
        '#href=["\']([^"\']*?/foods/[^"\']+)["\']#i',
    ];

    $foundUrls = [];

    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $html, $matches)) {
            foreach ($matches[1] as $href) {
                // Skip if already found
                if (isset($foundUrls[$href])) continue;

                // Skip non-product patterns
                if (preg_match('#/(collections|categories|category|blog|article|cart|checkout|account|login|signup|search|page|tag)/|\.js$|\.css$#i', $href)) {
                    continue;
                }

                // Make absolute URL
                if (strpos($href, 'http') !== 0) {
                    if (strpos($href, '/') === 0) {
                        $href = $baseHost . $href;
                    } else {
                        $href = $baseHost . '/' . $href;
                    }
                }

                $foundUrls[$href] = true;
                $links[] = [
                    'href' => $href,
                    'isProduct' => true
                ];

                // Limit to 50 links
                if (count($links) >= 50) break 2;
            }
        }
    }

    // For Goldbelly-style sites: look for /vendor-name/product-name patterns (2 segments)
    // These are links with exactly 2 path segments where both contain hyphens
    if (preg_match_all('#href=["\']/?([a-zA-Z][a-zA-Z0-9-]+/[a-zA-Z][a-zA-Z0-9-]+)(?:\?[^"\']*)?["\']#i', $html, $twoSegmentMatches)) {
        foreach ($twoSegmentMatches[1] as $path) {
            if (count($links) >= 50) break;

            // Skip if already found
            $href = '/' . ltrim($path, '/');
            if (isset($foundUrls[$href])) continue;

            // Must have at least 2 hyphens total (indicating descriptive names)
            if (substr_count($path, '-') < 2) continue;

            // Skip known non-product first segments
            $segments = explode('/', $path);
            $firstSegment = strtolower($segments[0]);
            if (in_array($firstSegment, ['collections', 'categories', 'foods', 'restaurants', 'spotlight',
                'blog', 'article', 'cart', 'checkout', 'account', 'login', 'signup', 'search',
                'page', 'tag', 'corporate', 'about', 'contact', 'help', 'faq', 'press', 'careers',
                'terms', 'privacy', 'shipping', 'returns', 'tracking', 'gift-cards', 'subscriptions'])) {
                continue;
            }

            // Both segments should be long enough (vendor name and product name)
            if (strlen($segments[0]) < 3 || strlen($segments[1]) < 5) continue;

            $fullUrl = $baseHost . $href;
            if (isset($foundUrls[$fullUrl])) continue;

            $foundUrls[$fullUrl] = true;
            $foundUrls[$href] = true;
            $links[] = [
                'href' => $fullUrl,
                'isProduct' => true,
                'source' => 'two_segment_pattern'
            ];
        }
    }

    return $links;
}

/**
 * Smart fetch - tries regular fetch first, falls back to ScrapingBee for JS-heavy sites
 *
 * @param string $url URL to fetch
 * @param bool $forceJsRender Force JS rendering (use ScrapingBee)
 * @return array Result with 'success', 'html', 'source' keys
 */
function fetchUrlSmart($url, $forceJsRender = false) {
    // If forcing JS render, go straight to ScrapingBee
    if ($forceJsRender && isScrapingBeeAvailable()) {
        return fetchUrlWithScrapingBee($url, true);
    }

    // Try regular fetch first
    $result = fetchUrlSafe($url);

    // If regular fetch succeeded, return it
    if ($result['success']) {
        $result['source'] = 'curl';
        return $result;
    }

    // If regular fetch failed and ScrapingBee is available, try it
    if (isScrapingBeeAvailable()) {
        return fetchUrlWithScrapingBee($url, true);
    }

    return $result;
}

function fetchUrl($url) {
    $ch = curl_init();

    // Parse the URL to get the host for Referer header
    $parsedUrl = parse_url($url);
    $host = $parsedUrl['host'] ?? '';
    $scheme = $parsedUrl['scheme'] ?? 'https';
    $referer = $scheme . '://' . $host . '/';

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        // Use a more recent Chrome user agent
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'Accept-Language: en-US,en;q=0.9',
            'Accept-Encoding: gzip, deflate, br',
            'Connection: keep-alive',
            'Cache-Control: max-age=0',
            'Referer: ' . $referer,
            'Sec-Ch-Ua: "Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"',
            'Sec-Ch-Ua-Mobile: ?0',
            'Sec-Ch-Ua-Platform: "Windows"',
            'Sec-Fetch-Dest: document',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-Site: same-origin',
            'Sec-Fetch-User: ?1',
            'Upgrade-Insecure-Requests: 1',
        ],
        CURLOPT_ENCODING => '', // Handle compressed responses
        CURLOPT_COOKIEJAR => sys_get_temp_dir() . '/article_analyzer_cookies.txt',
        CURLOPT_COOKIEFILE => sys_get_temp_dir() . '/article_analyzer_cookies.txt',
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);

    curl_close($ch);

    // Check for cURL errors
    if ($curlErrno !== 0) {
        throw new Exception("Connection error: $curlError (code: $curlErrno)");
    }

    // Check HTTP status code
    if ($httpCode === 0) {
        throw new Exception("Could not connect to the server. The site may be down or blocking requests.");
    }

    if ($httpCode >= 400) {
        $statusMessages = [
            403 => "Access forbidden - the site is blocking our request",
            404 => "Page not found - the URL may be incorrect",
            429 => "Too many requests - please wait and try again",
            500 => "Server error on the target website",
            502 => "Bad gateway - the site may be experiencing issues",
            503 => "Service unavailable - the site may be under maintenance",
        ];
        $message = $statusMessages[$httpCode] ?? "HTTP error $httpCode";
        throw new Exception($message);
    }

    if (empty($response)) {
        throw new Exception("Empty response received from the server");
    }

    return $response;
}

function extractMainContent($dom, $xpath) {
    // Try to find the main article content
    $contentSelectors = [
        '//article',
        '//*[@class="post-content"]',
        '//*[@class="entry-content"]',
        '//*[@class="article-content"]',
        '//*[@class="content"]',
        '//*[@id="content"]',
        '//main',
        '//*[@role="main"]',
        '//*[@class="blog-post"]',
        '//*[@class="post"]',
        // Product page selectors
        '//*[contains(@class, "product-description")]',
        '//*[contains(@class, "product-details")]',
        '//*[contains(@class, "product-info")]',
        '//*[contains(@class, "pdp-")]',
        '//*[@id="product-description"]',
        '//*[@id="productDescription"]',
        '//*[contains(@class, "ProductDescription")]',
        '//*[contains(@class, "product__description")]',
    ];

    $content = '';

    foreach ($contentSelectors as $selector) {
        $nodes = $xpath->query($selector);
        if ($nodes->length > 0) {
            $content = getTextContent($nodes->item(0));
            if (strlen($content) > 200) { // Lower threshold for product pages
                break;
            }
        }
    }

    // Fallback to body if no main content found
    if (strlen($content) < 100) {
        $body = $xpath->query('//body');
        if ($body->length > 0) {
            $content = getTextContent($body->item(0));
        }
    }

    // Clean up the content
    $content = preg_replace('/\s+/', ' ', $content);
    $content = trim($content);

    // Limit content length for API
    if (strlen($content) > 15000) {
        $content = substr($content, 0, 15000) . '...';
    }

    return $content;
}

function getTextContent($node) {
    $text = '';

    // Skip script and style elements
    if ($node->nodeName === 'script' || $node->nodeName === 'style' ||
        $node->nodeName === 'nav' || $node->nodeName === 'header' ||
        $node->nodeName === 'footer' || $node->nodeName === 'aside') {
        return '';
    }

    if ($node->nodeType === XML_TEXT_NODE) {
        return $node->textContent;
    }

    if ($node->hasChildNodes()) {
        foreach ($node->childNodes as $child) {
            $text .= getTextContent($child) . ' ';
        }
    }

    return $text;
}

/**
 * Check if a link is internal (same domain) or external
 * @param string $href The href attribute value
 * @param string $domain The current page's domain (e.g., www.example.com)
 * @param string $rootDomain The root domain (e.g., example.com)
 * @return bool True if the link is internal, false if external
 */
function isInternalLink($href, $domain, $rootDomain) {
    // Empty or anchor-only links are internal
    if (empty($href) || strpos($href, '#') === 0) {
        return true;
    }

    // Skip javascript, mailto, tel links
    if (preg_match('/^(javascript:|mailto:|tel:)/i', $href)) {
        return false;
    }

    // Relative URLs (no protocol) are internal
    if (!preg_match('/^https?:\/\//i', $href)) {
        return true;
    }

    // Absolute URL - check if same domain
    $linkDomain = parse_url($href, PHP_URL_HOST);
    if (!$linkDomain) {
        return true; // Can't parse, assume internal
    }

    // Direct domain match
    if (strtolower($linkDomain) === strtolower($domain)) {
        return true;
    }

    // Check root domain match (handles www vs non-www, subdomains)
    $linkDomainParts = explode('.', strtolower($linkDomain));
    $linkRootDomain = count($linkDomainParts) >= 2
        ? $linkDomainParts[count($linkDomainParts) - 2] . '.' . $linkDomainParts[count($linkDomainParts) - 1]
        : strtolower($linkDomain);

    return $linkRootDomain === strtolower($rootDomain);
}

/**
 * Analyze a table to determine if it's a useful comparison/data table
 * @param DOMElement $table The table element to analyze
 * @param DOMXPath $xpath The XPath object for querying
 * @return array Analysis results including isUseful and isComparison flags
 */
function analyzeTable($table, $xpath) {
    $result = [
        'isUseful' => false,
        'isComparison' => false,
        'rows' => 0,
        'cols' => 0,
        'hasHeaders' => false,
        'dataCells' => 0,
        'textDensity' => 0,
        'reason' => ''
    ];

    // Get all rows
    $rows = $xpath->query('.//tr', $table);
    $result['rows'] = $rows->length;

    // Need at least 2 rows (header + 1 data row minimum)
    if ($rows->length < 2) {
        $result['reason'] = 'Too few rows';
        return $result;
    }

    // Analyze columns - check first few rows for consistency
    $colCounts = [];
    $maxCols = 0;
    foreach ($rows as $row) {
        $cells = $xpath->query('.//td | .//th', $row);
        $colCount = 0;
        foreach ($cells as $cell) {
            $colspan = $cell->getAttribute('colspan');
            $colCount += $colspan ? (int)$colspan : 1;
        }
        $colCounts[] = $colCount;
        $maxCols = max($maxCols, $colCount);
    }
    $result['cols'] = $maxCols;

    // Need at least 2 columns for comparison
    if ($maxCols < 2) {
        $result['reason'] = 'Too few columns';
        return $result;
    }

    // Check for header row (th elements or first row with distinct styling)
    $headerCells = $xpath->query('.//thead//th | .//tr[1]//th', $table);
    $result['hasHeaders'] = $headerCells->length > 0;

    // Also check if first row looks like a header even without th
    if (!$result['hasHeaders'] && $rows->length > 0) {
        $firstRow = $rows->item(0);
        $firstRowCells = $xpath->query('.//td | .//th', $firstRow);
        if ($firstRowCells->length >= 2) {
            // Check if first row text is shorter (typical header behavior)
            $firstRowText = '';
            foreach ($firstRowCells as $cell) {
                $firstRowText .= trim($cell->textContent) . ' ';
            }
            if (strlen(trim($firstRowText)) < 200) {
                $result['hasHeaders'] = true;
            }
        }
    }

    // Count data cells and calculate text density
    $allCells = $xpath->query('.//td | .//th', $table);
    $result['dataCells'] = $allCells->length;
    $totalText = 0;
    $nonEmptyCells = 0;

    foreach ($allCells as $cell) {
        $cellText = trim($cell->textContent);
        if (!empty($cellText)) {
            $nonEmptyCells++;
            $totalText += strlen($cellText);
        }
    }

    // Text density: average characters per cell
    $result['textDensity'] = $result['dataCells'] > 0 ? round($totalText / $result['dataCells']) : 0;

    // Determine if table is useful (data table, not layout table)
    // Criteria:
    // - At least 2 rows and 2 columns
    // - Has headers OR at least 3 rows
    // - At least 50% of cells have content
    // - Not likely a layout table (check for nested tables, forms, etc.)

    $cellFillRate = $result['dataCells'] > 0 ? ($nonEmptyCells / $result['dataCells']) : 0;

    // Check for signs of layout table
    $nestedTables = $xpath->query('.//table', $table);
    $forms = $xpath->query('.//form | .//input | .//button', $table);
    $isLayoutTable = $nestedTables->length > 0 || $forms->length > 3;

    // Check table classes/roles for layout indicators
    $tableClass = strtolower($table->getAttribute('class') ?? '');
    $tableRole = strtolower($table->getAttribute('role') ?? '');
    if (strpos($tableClass, 'layout') !== false ||
        strpos($tableClass, 'nav') !== false ||
        $tableRole === 'presentation') {
        $isLayoutTable = true;
    }

    if ($isLayoutTable) {
        $result['reason'] = 'Layout table detected';
        return $result;
    }

    // Must have reasonable data
    if ($cellFillRate < 0.3) {
        $result['reason'] = 'Too many empty cells';
        return $result;
    }

    // Minimum threshold for useful table
    if ($result['rows'] >= 2 && $result['cols'] >= 2 &&
        ($result['hasHeaders'] || $result['rows'] >= 3)) {
        $result['isUseful'] = true;
    }

    // Determine if it's a comparison table
    // Comparison tables typically have:
    // - 3+ columns (comparing multiple items)
    // - Headers that name the items being compared OR feature names
    // - Multiple rows of comparable data
    // - OR 3+ rows with 2+ columns (features as rows, items as columns)

    if ($result['isUseful']) {
        // Strong comparison indicators
        $isComparison = false;

        // Pattern 1: Multiple columns (3+) comparing items side by side
        if ($result['cols'] >= 3 && $result['rows'] >= 3) {
            $isComparison = true;
        }

        // Pattern 2: 2 columns but many rows (feature comparison list)
        if ($result['cols'] >= 2 && $result['rows'] >= 5 && $result['hasHeaders']) {
            $isComparison = true;
        }

        // Pattern 3: Check for comparison-related keywords in headers
        if ($result['hasHeaders']) {
            $headerText = '';
            foreach ($headerCells as $cell) {
                $headerText .= ' ' . strtolower(trim($cell->textContent));
            }

            // Also check first row if no th elements
            if (empty(trim($headerText)) && $rows->length > 0) {
                $firstRow = $rows->item(0);
                $firstRowCells = $xpath->query('.//td | .//th', $firstRow);
                foreach ($firstRowCells as $cell) {
                    $headerText .= ' ' . strtolower(trim($cell->textContent));
                }
            }

            $comparisonKeywords = [
                'vs', 'versus', 'compare', 'comparison', 'feature', 'price',
                'cost', 'plan', 'tier', 'option', 'pro', 'con', 'advantage',
                'specification', 'spec', 'model', 'product', 'service',
                'basic', 'premium', 'enterprise', 'free', 'paid', 'rating',
                'score', 'yes', 'no', '✓', '✗', '✔', '✘', 'included', 'supported'
            ];

            foreach ($comparisonKeywords as $keyword) {
                if (strpos($headerText, $keyword) !== false) {
                    $isComparison = true;
                    break;
                }
            }
        }

        // Pattern 4: Check for checkmarks, yes/no patterns in cells (common in comparisons)
        $tableText = strtolower($table->textContent);
        $comparisonPatterns = ['✓', '✗', '✔', '✘', '★', '●', '○'];
        $patternCount = 0;
        foreach ($comparisonPatterns as $pattern) {
            $patternCount += substr_count($tableText, $pattern);
        }
        if ($patternCount >= 3) {
            $isComparison = true;
        }

        // Also check for yes/no patterns
        $yesNoCount = preg_match_all('/\b(yes|no)\b/i', $tableText);
        if ($yesNoCount >= 4) {
            $isComparison = true;
        }

        $result['isComparison'] = $isComparison;
        $result['reason'] = $isComparison ? 'Comparison table detected' : 'Data table (non-comparison)';
    }

    return $result;
}

function calculateMetrics($dom, $xpath, $content, $url, $rawHtml = '') {
    // Word count
    $words = str_word_count($content);

    // Reading time (average 200 words per minute)
    $readingTime = ceil($words / 200);

    // Paragraph count
    $paragraphs = $xpath->query('//p');
    $paragraphCount = 0;
    $totalParagraphWords = 0;

    foreach ($paragraphs as $p) {
        $pText = trim($p->textContent);
        if (strlen($pText) > 50) { // Only count substantial paragraphs
            $paragraphCount++;
            $totalParagraphWords += str_word_count($pText);
        }
    }

    $avgParagraphLength = $paragraphCount > 0 ? round($totalParagraphWords / $paragraphCount) : 0;

    // Headings
    $h2 = $xpath->query('//h2');
    $h3 = $xpath->query('//h3');
    $h4 = $xpath->query('//h4');
    $headingCount = $h2->length + $h3->length + $h4->length;
    $hasHeadings = $headingCount > 0;

    // Lists
    $lists = $xpath->query('//ul | //ol');
    $hasLists = $lists->length > 0;
    $listCount = $lists->length;

    // Tables - detect useful comparison/data tables (not just any table)
    $tables = $xpath->query('//table');
    $tableCount = $tables->length;
    $usefulTableCount = 0;
    $tableAnalysis = [];

    foreach ($tables as $table) {
        $tableInfo = analyzeTable($table, $xpath);
        if ($tableInfo['isUseful']) {
            $usefulTableCount++;
            $tableAnalysis[] = $tableInfo;
        }
    }

    $hasTables = $usefulTableCount > 0;
    $hasComparisonTable = false;

    // Check if any table appears to be a comparison table
    foreach ($tableAnalysis as $info) {
        if ($info['isComparison']) {
            $hasComparisonTable = true;
            break;
        }
    }

    // Images
    $images = $xpath->query('//img');
    $imageCount = 0;
    foreach ($images as $img) {
        $src = $img->getAttribute('src');
        $alt = $img->getAttribute('alt');
        // Filter out tiny images (likely icons/tracking pixels)
        $width = $img->getAttribute('width');
        $height = $img->getAttribute('height');
        if ((!$width || $width > 50) && (!$height || $height > 50)) {
            $imageCount++;
        }
    }

    // Videos - detect various video embed types
    $videoCount = 0;
    $videoSources = [];

    // Native HTML5 video elements
    $videoElements = $xpath->query('//video');
    $videoCount += $videoElements->length;
    if ($videoElements->length > 0) {
        $videoSources[] = 'HTML5 Video';
    }

    // YouTube embeds (iframe)
    $youtubeIframes = $xpath->query('//iframe[contains(@src, "youtube.com") or contains(@src, "youtu.be") or contains(@data-src, "youtube.com")]');
    $videoCount += $youtubeIframes->length;
    if ($youtubeIframes->length > 0) {
        $videoSources[] = 'YouTube (' . $youtubeIframes->length . ')';
    }

    // Vimeo embeds
    $vimeoIframes = $xpath->query('//iframe[contains(@src, "vimeo.com") or contains(@data-src, "vimeo.com")]');
    $videoCount += $vimeoIframes->length;
    if ($vimeoIframes->length > 0) {
        $videoSources[] = 'Vimeo (' . $vimeoIframes->length . ')';
    }

    // Wistia embeds
    $wistiaElements = $xpath->query('//iframe[contains(@src, "wistia")] | //*[contains(@class, "wistia")]');
    $wistiaCount = 0;
    foreach ($wistiaElements as $el) {
        $wistiaCount++;
    }
    if ($wistiaCount > 0) {
        $videoCount += $wistiaCount;
        $videoSources[] = 'Wistia (' . $wistiaCount . ')';
    }

    // Dailymotion embeds
    $dailymotionIframes = $xpath->query('//iframe[contains(@src, "dailymotion.com")]');
    $videoCount += $dailymotionIframes->length;
    if ($dailymotionIframes->length > 0) {
        $videoSources[] = 'Dailymotion (' . $dailymotionIframes->length . ')';
    }

    // TikTok embeds
    $tiktokElements = $xpath->query('//iframe[contains(@src, "tiktok.com")] | //blockquote[contains(@class, "tiktok")]');
    $tiktokCount = 0;
    foreach ($tiktokElements as $el) {
        $tiktokCount++;
    }
    if ($tiktokCount > 0) {
        $videoCount += $tiktokCount;
        $videoSources[] = 'TikTok (' . $tiktokCount . ')';
    }

    // Twitter/X video embeds
    $twitterElements = $xpath->query('//iframe[contains(@src, "twitter.com") or contains(@src, "x.com")] | //blockquote[contains(@class, "twitter-video")]');
    $twitterCount = 0;
    foreach ($twitterElements as $el) {
        $twitterCount++;
    }
    if ($twitterCount > 0) {
        $videoCount += $twitterCount;
        $videoSources[] = 'Twitter/X (' . $twitterCount . ')';
    }

    // Loom embeds
    $loomIframes = $xpath->query('//iframe[contains(@src, "loom.com")]');
    $videoCount += $loomIframes->length;
    if ($loomIframes->length > 0) {
        $videoSources[] = 'Loom (' . $loomIframes->length . ')';
    }

    // Generic video iframes (other video platforms)
    $genericVideoIframes = $xpath->query('//iframe[contains(@src, "video") or contains(@src, "embed") or contains(@src, "player")]');
    $otherVideoCount = 0;
    foreach ($genericVideoIframes as $iframe) {
        $src = $iframe->getAttribute('src');
        // Exclude already counted sources
        if (!preg_match('/(youtube|vimeo|wistia|dailymotion|tiktok|twitter|loom)/i', $src)) {
            $otherVideoCount++;
        }
    }
    if ($otherVideoCount > 0) {
        $videoCount += $otherVideoCount;
        $videoSources[] = 'Other (' . $otherVideoCount . ')';
    }

    $hasVideos = $videoCount > 0;

    // Parse URL to get domain for link classification
    $parsedUrl = parse_url($url);
    $domain = $parsedUrl['host'] ?? '';
    // Get root domain (e.g., example.com from www.example.com or blog.example.com)
    $domainParts = explode('.', $domain);
    $rootDomain = count($domainParts) >= 2
        ? $domainParts[count($domainParts) - 2] . '.' . $domainParts[count($domainParts) - 1]
        : $domain;

    // Count all links and classify them
    $links = $xpath->query('//a[@href]');
    $externalLinkCount = 0;
    $internalLinkCount = 0;
    $externalDomains = []; // Track unique external domains

    foreach ($links as $link) {
        $href = $link->getAttribute('href');

        // Skip anchors, javascript, mailto, tel links
        if (empty($href) ||
            strpos($href, '#') === 0 ||
            strpos($href, 'javascript:') === 0 ||
            strpos($href, 'mailto:') === 0 ||
            strpos($href, 'tel:') === 0) {
            continue;
        }

        // Check if it's an absolute URL
        if (preg_match('/^https?:\/\//i', $href)) {
            $linkDomain = parse_url($href, PHP_URL_HOST);
            if ($linkDomain) {
                // Check if it's the same domain or a subdomain
                $linkRootDomain = '';
                $linkDomainParts = explode('.', $linkDomain);
                if (count($linkDomainParts) >= 2) {
                    $linkRootDomain = $linkDomainParts[count($linkDomainParts) - 2] . '.' . $linkDomainParts[count($linkDomainParts) - 1];
                }

                if ($linkDomain === $domain || $linkRootDomain === $rootDomain) {
                    $internalLinkCount++;
                } else {
                    $externalLinkCount++;
                    $externalDomains[$linkDomain] = true;
                }
            }
        } else {
            // Relative URLs are internal links
            $internalLinkCount++;
        }
    }

    // Citations/References - improved detection to avoid false positives
    // A "citation" is a reference to a source that backs up a claim, NOT just a list of external links
    $hasCitations = false;
    $citationScore = 0;

    // 1. Check for academic/authoritative citation links (strongest signal)
    $academicCitationPatterns = [
        '//a[contains(@href, "doi.org")]',
        '//a[contains(@href, "pubmed")]',
        '//a[contains(@href, "scholar.google")]',
        '//a[contains(@href, "ncbi.nlm.nih.gov")]',
        '//a[contains(@href, "arxiv.org")]',
        '//a[contains(@href, "jstor.org")]',
        '//a[contains(@href, "sciencedirect")]',
        '//a[contains(@href, "nature.com")]',
        '//a[contains(@href, "springer.com")]',
        '//a[contains(@href, "wiley.com")]',
    ];

    foreach ($academicCitationPatterns as $pattern) {
        $citations = $xpath->query($pattern);
        if ($citations->length > 0) {
            $hasCitations = true;
            $citationScore += $citations->length * 2; // Academic sources worth more
            break;
        }
    }

    // 2. Check for explicit citation markup
    if (!$hasCitations) {
        $citationMarkupPatterns = [
            '//*[contains(@class, "citation")]',
            '//*[contains(@class, "reference")]',
            '//*[contains(@id, "references")]',
            '//*[contains(@class, "footnote")]',
            '//*[contains(@class, "sources")]',
            '//cite',
            '//blockquote[@cite]',
            '//*[contains(@class, "bibliography")]',
        ];

        foreach ($citationMarkupPatterns as $pattern) {
            $citations = $xpath->query($pattern);
            if ($citations->length > 0) {
                $hasCitations = true;
                $citationScore += $citations->length;
                break;
            }
        }
    }

    // 3. Check content for citation text patterns (e.g., [1], (Smith, 2024))
    if (!$hasCitations) {
        // Look for formal citation patterns - numbered references [1], [2], author-year citations
        // Must be strict: [1] style or (Author, 2024) style only
        $formalCitationPattern = '/\[\d+\]|\([A-Z][a-z]+(?:\s+(?:et\s+al\.?|&\s+[A-Z][a-z]+))?,?\s*\d{4}\)/';
        if (preg_match($formalCitationPattern, $content)) {
            $hasCitations = true;
        }
    }

    // 4. Check for "References" section header (but NOT "Sources" as that's too common for recipe sites)
    if (!$hasCitations) {
        $referenceHeaders = $xpath->query('//h2[translate(normalize-space(.), "REFERENCES", "references")="references"] | //h3[translate(normalize-space(.), "REFERENCES", "references")="references"] | //h2[contains(., "Bibliography")] | //h3[contains(., "Bibliography")]');
        if ($referenceHeaders->length > 0) {
            $hasCitations = true;
        }
    }

    // NOTE: We no longer count generic external links as citations
    // A blog post linking to 50 other blogs is NOT the same as citing sources
    $uniqueExternalDomains = count($externalDomains);

    // Author info - improved detection to avoid false positives
    // Only detect author from STRUCTURED DATA, not from random HTML classes
    $hasAuthor = false;
    $authorDebug = ['source' => null];

    // 1. Check JSON-LD structured data for author - MUST parse the JSON properly
    $jsonLdScripts = $xpath->query('//script[@type="application/ld+json"]');
    foreach ($jsonLdScripts as $script) {
        $jsonContent = $script->textContent;
        $data = @json_decode($jsonContent, true);
        if ($data) {
            // Handle @graph array
            $items = isset($data['@graph']) ? $data['@graph'] : [$data];
            foreach ($items as $item) {
                // Only check Article types (not WebPage, WebSite, etc.)
                $type = $item['@type'] ?? '';
                if (in_array($type, ['Article', 'NewsArticle', 'BlogPosting', 'TechArticle', 'ScholarlyArticle'])) {
                    if (isset($item['author']) && !empty($item['author'])) {
                        $hasAuthor = true;
                        $authorDebug['source'] = 'json-ld';
                        break 2;
                    }
                }
            }
        }
    }

    // 2. Check meta tag for author
    if (!$hasAuthor) {
        $metaAuthor = $xpath->query('//meta[@name="author"]/@content');
        if ($metaAuthor->length > 0 && trim($metaAuthor->item(0)->nodeValue) !== '') {
            $hasAuthor = true;
            $authorDebug['source'] = 'meta-tag';
        }
    }

    // 3. Check schema.org itemprop="author" (microdata)
    if (!$hasAuthor) {
        $schemaAuthor = $xpath->query('//*[@itemprop="author"]');
        if ($schemaAuthor->length > 0) {
            $hasAuthor = true;
            $authorDebug['source'] = 'microdata';
        }
    }

    // NOTE: We no longer check for class="author" patterns because they cause too many false positives
    // on pages that list or discuss multiple authors/bloggers

    // Title
    $title = '';
    $titleNode = $xpath->query('//title');
    if ($titleNode->length > 0) {
        $title = trim($titleNode->item(0)->textContent);
    }

    $h1 = $xpath->query('//h1');
    $articleTitle = '';
    if ($h1->length > 0) {
        $articleTitle = trim($h1->item(0)->textContent);
    }

    // Date detection - separate schema/meta dates from visible dates
    // Schema dates are good for SEO but readers need to SEE the date on the page
    $hasDate = false;
    $publishDate = null;
    $publishDateSource = null; // 'schema', 'meta', 'visible', or 'both'
    $hasVisibleDate = false;
    $hasSchemaDate = false;
    $schemaPublishDate = null;
    $visiblePublishDate = null;

    // ========================================
    // PART 1: Check for SCHEMA/META dates (not visible to users)
    // ========================================
    if (!empty($rawHtml)) {
        // JSON-LD datePublished
        $jsonLdPatterns = [
            '/"datePublished"\s*:\s*"([^"]+)"/i',
            "/['\"]datePublished['\"]\s*:\s*['\"]([^'\"]+)['\"]/i",
        ];
        foreach ($jsonLdPatterns as $pattern) {
            if (preg_match($pattern, $rawHtml, $matches)) {
                $hasSchemaDate = true;
                $schemaPublishDate = $matches[1];
                break;
            }
        }

        // article:published_time meta tag
        if (!$hasSchemaDate) {
            if (preg_match('/<meta[^>]+property\s*=\s*["\']article:published_time["\'][^>]+content\s*=\s*["\']([^"\']+)["\']/i', $rawHtml, $matches) ||
                preg_match('/<meta[^>]+content\s*=\s*["\']([^"\']+)["\'][^>]+property\s*=\s*["\']article:published_time["\']/i', $rawHtml, $matches)) {
                $hasSchemaDate = true;
                $schemaPublishDate = $matches[1];
            }
        }

        // og:article:published_time
        if (!$hasSchemaDate && preg_match('/<meta[^>]+property\s*=\s*["\']og:article:published_time["\'][^>]+content\s*=\s*["\']([^"\']+)["\']/i', $rawHtml, $matches)) {
            $hasSchemaDate = true;
            $schemaPublishDate = $matches[1];
        }

        // Other meta date tags
        if (!$hasSchemaDate && preg_match('/<meta[^>]+name\s*=\s*["\'](?:publish[_-]?date|published|date|DC\.date|dcterms\.created)["\'][^>]+content\s*=\s*["\']([^"\']+)["\']/i', $rawHtml, $matches)) {
            $hasSchemaDate = true;
            $schemaPublishDate = $matches[1];
        }
    }

    // XPath for meta dates
    if (!$hasSchemaDate) {
        $metaDatePatterns = [
            '//meta[@property="article:published_time"]/@content',
            '//meta[@property="og:article:published_time"]/@content',
            '//meta[@name="publish-date"]/@content',
            '//meta[@name="date"]/@content',
            '//meta[@name="DC.date"]/@content',
            '//meta[@name="dcterms.created"]/@content',
        ];
        foreach ($metaDatePatterns as $pattern) {
            $dates = $xpath->query($pattern);
            if ($dates->length > 0) {
                $hasSchemaDate = true;
                $schemaPublishDate = $dates->item(0)->nodeValue;
                break;
            }
        }
    }

    // ========================================
    // PART 2: Check for VISIBLE dates (what users can see)
    // IMPORTANT: Only check in article header/meta areas, NOT in comments or content
    // ========================================
    $visibleDateDebug = ['source' => null];

    // Time elements with datetime - but ONLY in header/article-meta areas
    $timePatterns = [
        '//article//header//time[@datetime]',
        '//*[contains(@class, "post-meta")]//time[@datetime]',
        '//*[contains(@class, "entry-meta")]//time[@datetime]',
        '//*[contains(@class, "article-header")]//time[@datetime]',
        '//*[contains(@class, "post-header")]//time[@datetime]',
    ];
    foreach ($timePatterns as $pattern) {
        $timeElements = $xpath->query($pattern);
        foreach ($timeElements as $timeEl) {
            $visibleText = trim($timeEl->textContent);
            if (!empty($visibleText) && strlen($visibleText) > 3) {
                $hasVisibleDate = true;
                $visiblePublishDate = $timeEl->getAttribute('datetime') ?: $visibleText;
                $visibleDateDebug['source'] = 'time-element';
                break 2;
            }
        }
    }

    // Check itemprop="datePublished" elements that have visible text
    if (!$hasVisibleDate) {
        $schemaDateElements = $xpath->query('//*[@itemprop="datePublished"]');
        foreach ($schemaDateElements as $dateEl) {
            $visibleText = trim($dateEl->textContent);
            if (!empty($visibleText) && strlen($visibleText) > 3) {
                $hasVisibleDate = true;
                $visiblePublishDate = $dateEl->getAttribute('content') ?: $dateEl->getAttribute('datetime') ?: $visibleText;
                $visibleDateDebug['source'] = 'itemprop-datePublished';
                break;
            }
        }
    }

    // Check common date class patterns - ONLY in header/meta areas
    if (!$hasVisibleDate) {
        $visibleDatePatterns = [
            '//*[contains(@class, "post-meta")]//*[contains(@class, "publish")]',
            '//*[contains(@class, "entry-meta")]//*[contains(@class, "publish")]',
            '//*[contains(@class, "post-meta")]//*[contains(@class, "date")]',
            '//*[contains(@class, "entry-meta")]//*[contains(@class, "date")]',
            '//article//header//*[contains(@class, "date")]',
            '//*[contains(@class, "article-header")]//*[contains(@class, "date")]',
        ];

        foreach ($visibleDatePatterns as $pattern) {
            $dates = $xpath->query($pattern);
            if ($dates->length > 0) {
                $dateNode = $dates->item(0);
                $visibleText = trim($dateNode->textContent);
                if (!empty($visibleText) && strlen($visibleText) > 3 && strlen($visibleText) < 100) {
                    $hasVisibleDate = true;
                    $visiblePublishDate = $dateNode->getAttribute('datetime') ?: $visibleText;
                    $visibleDateDebug['source'] = 'date-class-in-header';
                    break;
                }
            }
        }
    }

    // NOTE: We no longer check for relative dates ("ago", "yesterday") as these cause false positives
    // in comments sections and content

    // ========================================
    // PART 3: Combine results
    // ========================================
    $hasDate = $hasSchemaDate || $hasVisibleDate;

    if ($hasVisibleDate && $hasSchemaDate) {
        $publishDateSource = 'both';
        $publishDate = $schemaPublishDate; // Prefer schema for the actual date value
    } elseif ($hasVisibleDate) {
        $publishDateSource = 'visible';
        $publishDate = $visiblePublishDate;
    } elseif ($hasSchemaDate) {
        $publishDateSource = 'schema';
        $publishDate = $schemaPublishDate;
    }

    // ============================================
    // CONTENT QUALITY SIGNALS
    // ============================================

    // Reading Level (Flesch-Kincaid)
    $readingLevel = calculateReadingLevel($content);

    // Sentence Analysis
    $sentenceAnalysis = analyzeSentences($content);

    // Keyword Density (detect potential stuffing)
    $keywordAnalysis = analyzeKeywordDensity($content);

    // Code Blocks
    $codeBlocks = $xpath->query('//pre | //code');
    $hasCodeBlocks = $codeBlocks->length > 0;
    $codeBlockCount = $codeBlocks->length;

    // Table of Contents
    $hasTOC = false;
    $tocPatterns = [
        '//*[contains(@class, "toc")]',
        '//*[contains(@class, "table-of-contents")]',
        '//*[contains(@id, "toc")]',
        '//*[contains(@class, "contents")]',
        '//nav[contains(@class, "article")]',
    ];
    foreach ($tocPatterns as $pattern) {
        $toc = $xpath->query($pattern);
        if ($toc->length > 0) {
            $hasTOC = true;
            break;
        }
    }

    // FAQ Section
    $hasFAQ = false;
    $faqPatterns = [
        '//*[contains(@class, "faq")]',
        '//*[contains(@id, "faq")]',
        '//script[@type="application/ld+json"][contains(., "FAQPage")]',
        '//*[contains(@itemtype, "FAQPage")]',
    ];
    foreach ($faqPatterns as $pattern) {
        $faq = $xpath->query($pattern);
        if ($faq->length > 0) {
            $hasFAQ = true;
            break;
        }
    }
    // Also check for FAQ in headings
    if (!$hasFAQ) {
        $faqHeadings = $xpath->query('//h2[contains(translate(., "FAQ", "faq"), "faq")] | //h3[contains(translate(., "FAQ", "faq"), "faq")]');
        $hasFAQ = $faqHeadings->length > 0;
    }

    // ============================================
    // TRUST & AUTHORITY SIGNALS
    // ============================================

    // HTTPS Check
    $isHTTPS = strpos($url, 'https://') === 0;

    // Schema Markup Detection - pass raw HTML for direct regex search
    $schemaMarkup = detectSchemaMarkup($dom, $xpath, $rawHtml);

    // Contact Information
    $contactInfo = detectContactInfo($dom, $xpath, $content);

    // Social Proof (comments, shares)
    $socialProof = detectSocialProof($dom, $xpath);

    // Author Bio Detection (more detailed than just hasAuthor)
    $authorDetails = detectAuthorDetails($dom, $xpath);

    // Authoritative Source Links (.edu, .gov, research sites)
    $authoritativeLinks = countAuthoritativeLinks($xpath);

    // Ad Density Detection
    $adDensity = detectAdDensity($dom, $xpath, $rawHtml);

    // Last Updated Date
    $lastUpdated = detectLastUpdated($dom, $xpath, $rawHtml);

    // Trust Pages Detection - Each detected separately
    // IMPORTANT: Only count links that point to the SAME DOMAIN (internal links)
    // Must match specific page types, not just any text containing keywords

    // About Us Page - must be same-domain link with "about" in URL path
    $hasAboutPage = false;
    $allLinks = $xpath->query('//a[@href]');
    foreach ($allLinks as $link) {
        $href = strtolower($link->getAttribute('href'));
        $linkText = strtolower(trim($link->textContent));

        // Check if URL contains /about or about-us or about.html etc.
        $isAboutUrl = preg_match('/\/about[-_]?(us|me|page)?([\/\.]|$)/i', $href) ||
                      preg_match('/\/who[-_]?(we[-_]?are|i[-_]?am)/i', $href);

        // Or link text is specifically "About" or "About Us" (not just contains "about")
        $isAboutText = preg_match('/^about(\s+us|\s+me)?$/i', $linkText);

        if (($isAboutUrl || $isAboutText) && isInternalLink($link->getAttribute('href'), $domain, $rootDomain)) {
            $hasAboutPage = true;
            break;
        }
    }

    // Terms & Conditions Page - must be same-domain link
    $hasTermsPage = false;
    foreach ($allLinks as $link) {
        $href = strtolower($link->getAttribute('href'));
        $linkText = strtolower(trim($link->textContent));

        // Check URL for terms, tos, terms-of-service, terms-of-use, conditions
        $isTermsUrl = preg_match('/\/(terms|tos|conditions|terms[-_]of[-_](service|use))/i', $href);

        // Or link text is specifically about terms
        $isTermsText = preg_match('/^terms(\s+(of\s+)?(service|use|&\s*conditions|and\s+conditions))?$/i', $linkText) ||
                       preg_match('/^conditions$/i', $linkText);

        if (($isTermsUrl || $isTermsText) && isInternalLink($link->getAttribute('href'), $domain, $rootDomain)) {
            $hasTermsPage = true;
            break;
        }
    }

    // Privacy Policy Page - must be same-domain link
    $hasPrivacyPolicy = false;
    foreach ($allLinks as $link) {
        $href = strtolower($link->getAttribute('href'));
        $linkText = strtolower(trim($link->textContent));

        // Check URL for privacy
        $isPrivacyUrl = preg_match('/\/privacy[-_]?(policy)?([\/\.]|$)/i', $href);

        // Or link text is specifically "Privacy" or "Privacy Policy"
        $isPrivacyText = preg_match('/^privacy(\s+policy)?$/i', $linkText);

        if (($isPrivacyUrl || $isPrivacyText) && isInternalLink($link->getAttribute('href'), $domain, $rootDomain)) {
            $hasPrivacyPolicy = true;
            break;
        }
    }

    // Cookies Policy Page - must be same-domain link
    $hasCookiesPolicy = false;
    foreach ($allLinks as $link) {
        $href = strtolower($link->getAttribute('href'));
        $linkText = strtolower(trim($link->textContent));

        // Check URL for cookie/cookies
        $isCookieUrl = preg_match('/\/cookie[s]?[-_]?(policy)?([\/\.]|$)/i', $href);

        // Or link text is specifically about cookies
        $isCookieText = preg_match('/^cookie[s]?(\s+policy)?$/i', $linkText);

        if (($isCookieUrl || $isCookieText) && isInternalLink($link->getAttribute('href'), $domain, $rootDomain)) {
            $hasCookiesPolicy = true;
            break;
        }
    }

    // Contact Page - must be same-domain link
    $hasContactPage = false;
    foreach ($allLinks as $link) {
        $href = strtolower($link->getAttribute('href'));
        $linkText = strtolower(trim($link->textContent));

        // Check URL for contact
        $isContactUrl = preg_match('/\/contact[-_]?(us|me|page)?([\/\.]|$)/i', $href) ||
                        preg_match('/\/get[-_]?in[-_]?touch/i', $href) ||
                        preg_match('/\/reach[-_]?(us|out)/i', $href);

        // Or link text is specifically "Contact" or "Contact Us"
        $isContactText = preg_match('/^contact(\s+us|\s+me)?$/i', $linkText) ||
                         preg_match('/^get\s+in\s+touch$/i', $linkText);

        if (($isContactUrl || $isContactText) && isInternalLink($link->getAttribute('href'), $domain, $rootDomain)) {
            $hasContactPage = true;
            break;
        }
    }

    // ============================================
    // AFFILIATE LINK & DISCLOSURE DETECTION
    // ============================================
    $affiliateInfo = detectAffiliateLinks($dom, $xpath, $rawHtml);

    // ============================================
    // PAGE TYPE DETECTION & PRODUCT METRICS
    // ============================================

    // Detect if this is a product page or article
    $pageType = detectPageType($dom, $xpath, $url, $rawHtml, $words, $hasAuthor);

    // Product-specific metrics (only collected if product page detected)
    $productMetrics = null;
    if ($pageType['pageType'] === 'product') {
        $productMetrics = [
            'shippingInfo' => detectShippingInfo($dom, $xpath, $rawHtml),
            'paymentMethods' => detectPaymentMethods($dom, $xpath, $rawHtml),
            'warrantyInfo' => detectWarrantyInfo($dom, $xpath, $rawHtml),
            'returnPolicy' => detectReturnPolicy($dom, $xpath, $rawHtml),
            'productSpecs' => detectProductSpecs($dom, $xpath, $rawHtml),
            'productReviews' => detectProductReviews($dom, $xpath, $rawHtml),
            'priceInfo' => detectPriceInfo($dom, $xpath, $rawHtml)
        ];
    }

    // WHOIS information for domain trust signals
    $whoisInfo = detectWhoisInfo($url);

    return [
        'title' => $articleTitle ?: $title,
        'wordCount' => $words,
        'readingTime' => $readingTime,
        'paragraphCount' => $paragraphCount,
        'avgParagraphLength' => $avgParagraphLength,
        'hasHeadings' => $hasHeadings,
        'headingCount' => $headingCount,
        'hasLists' => $hasLists,
        'listCount' => $listCount,
        'hasTables' => $hasTables,
        'hasComparisonTable' => $hasComparisonTable,
        'tableCount' => $tableCount,
        'usefulTableCount' => $usefulTableCount,
        'imageCount' => $imageCount,
        'hasVideos' => $hasVideos,
        'videoCount' => $videoCount,
        'videoSources' => $videoSources,
        'hasCitations' => $hasCitations ? true : false,
        'internalLinkCount' => $internalLinkCount,
        'externalLinkCount' => $externalLinkCount,
        'uniqueExternalDomains' => $uniqueExternalDomains,
        'hasAuthor' => $hasAuthor,
        'authorDebug' => $authorDebug, // Debug: shows what triggered author detection
        'hasDate' => $hasDate,
        'publishDate' => $publishDate,
        'publishDateSource' => $publishDateSource, // 'schema', 'visible', 'both', or null
        'hasVisibleDate' => $hasVisibleDate,
        'hasSchemaDate' => $hasSchemaDate,
        'visibleDateDebug' => $visibleDateDebug, // Debug: shows what triggered visible date

        // Content Quality Signals
        'readingLevel' => $readingLevel,
        'sentenceAnalysis' => $sentenceAnalysis,
        'keywordAnalysis' => $keywordAnalysis,
        'hasCodeBlocks' => $hasCodeBlocks,
        'codeBlockCount' => $codeBlockCount,
        'hasTOC' => $hasTOC,
        'hasFAQ' => $hasFAQ,

        // Trust & Authority Signals
        'isHTTPS' => $isHTTPS,
        'schemaMarkup' => $schemaMarkup,
        'contactInfo' => $contactInfo,
        'socialProof' => $socialProof,
        'authorDetails' => $authorDetails,
        'authoritativeLinks' => $authoritativeLinks,
        'adDensity' => $adDensity,
        'lastUpdated' => $lastUpdated,
        'hasAboutPage' => $hasAboutPage,
        'hasTermsPage' => $hasTermsPage,
        'hasPrivacyPolicy' => $hasPrivacyPolicy,
        'hasCookiesPolicy' => $hasCookiesPolicy,
        'hasContactPage' => $hasContactPage,

        // Affiliate Information
        'affiliateInfo' => $affiliateInfo,

        // Page Type Detection
        'pageType' => $pageType,
        'productMetrics' => $productMetrics,

        // WHOIS Information
        'whoisInfo' => $whoisInfo,
    ];
}

// ============================================
// CONTENT QUALITY HELPER FUNCTIONS
// ============================================

function calculateReadingLevel($content) {
    // Flesch-Kincaid Reading Ease Score
    $sentences = preg_split('/[.!?]+/', $content, -1, PREG_SPLIT_NO_EMPTY);
    $sentenceCount = count($sentences);

    $words = str_word_count($content);
    $syllables = countSyllables($content);

    if ($sentenceCount === 0 || $words === 0) {
        return [
            'score' => 0,
            'grade' => 'N/A',
            'level' => 'Unknown'
        ];
    }

    // Flesch Reading Ease formula
    $fleschScore = 206.835 - (1.015 * ($words / $sentenceCount)) - (84.6 * ($syllables / $words));
    $fleschScore = max(0, min(100, $fleschScore));

    // Flesch-Kincaid Grade Level
    $gradeLevel = (0.39 * ($words / $sentenceCount)) + (11.8 * ($syllables / $words)) - 15.59;
    $gradeLevel = max(0, round($gradeLevel, 1));

    // Determine reading level category
    if ($fleschScore >= 90) {
        $level = 'Very Easy';
    } elseif ($fleschScore >= 80) {
        $level = 'Easy';
    } elseif ($fleschScore >= 70) {
        $level = 'Fairly Easy';
    } elseif ($fleschScore >= 60) {
        $level = 'Standard';
    } elseif ($fleschScore >= 50) {
        $level = 'Fairly Difficult';
    } elseif ($fleschScore >= 30) {
        $level = 'Difficult';
    } else {
        $level = 'Very Difficult';
    }

    return [
        'score' => round($fleschScore, 1),
        'grade' => $gradeLevel,
        'level' => $level
    ];
}

function countSyllables($text) {
    $words = preg_split('/\s+/', strtolower($text));
    $totalSyllables = 0;

    foreach ($words as $word) {
        $word = preg_replace('/[^a-z]/', '', $word);
        if (empty($word)) continue;

        // Count vowel groups
        $syllables = preg_match_all('/[aeiouy]+/', $word, $matches);

        // Adjust for common patterns
        if (preg_match('/e$/', $word) && $syllables > 1) {
            $syllables--;
        }
        if (preg_match('/(le|les)$/', $word) && strlen($word) > 2) {
            $syllables++;
        }

        $totalSyllables += max(1, $syllables);
    }

    return $totalSyllables;
}

function analyzeSentences($content) {
    $sentences = preg_split('/[.!?]+/', $content, -1, PREG_SPLIT_NO_EMPTY);
    $sentences = array_filter($sentences, function($s) { return strlen(trim($s)) > 10; });

    if (count($sentences) === 0) {
        return [
            'count' => 0,
            'avgLength' => 0,
            'variety' => 0,
            'hasVariety' => false
        ];
    }

    $lengths = array_map(function($s) { return str_word_count($s); }, $sentences);
    $avgLength = round(array_sum($lengths) / count($lengths), 1);

    // Calculate standard deviation for variety
    $mean = $avgLength;
    $squaredDiffs = array_map(function($len) use ($mean) {
        return pow($len - $mean, 2);
    }, $lengths);
    $variance = array_sum($squaredDiffs) / count($lengths);
    $stdDev = sqrt($variance);

    // Variety score (higher std dev = more variety)
    $varietyScore = min(100, round($stdDev * 5));

    return [
        'count' => count($sentences),
        'avgLength' => $avgLength,
        'variety' => $varietyScore,
        'hasVariety' => $varietyScore > 20
    ];
}

function analyzeKeywordDensity($content) {
    // Comprehensive stop words list - common words that shouldn't count
    $stopWords = [
        // Common pronouns and articles
        'that', 'this', 'with', 'from', 'they', 'have', 'been', 'were', 'will',
        'would', 'could', 'should', 'their', 'there', 'which', 'about', 'into',
        'more', 'some', 'than', 'them', 'then', 'these', 'what', 'when', 'where',
        'your', 'also', 'just', 'only', 'other', 'such', 'very', 'even', 'most',
        'each', 'well', 'over', 'after', 'before', 'like', 'make', 'made', 'want',
        'need', 'know', 'think', 'come', 'take', 'give', 'look', 'find', 'here',
        'thing', 'things', 'being', 'become', 'becomes', 'getting',

        // Common verbs
        'does', 'doing', 'done', 'goes', 'going', 'gone', 'says', 'said', 'gets',
        'lets', 'keep', 'keeps', 'kept', 'help', 'helps', 'work', 'works', 'read',
        'write', 'show', 'shows', 'call', 'calls', 'used', 'using', 'uses',

        // Common adjectives/adverbs
        'good', 'great', 'best', 'better', 'first', 'last', 'long', 'little',
        'own', 'same', 'another', 'different', 'every', 'many', 'much', 'still',
        'often', 'really', 'right', 'while', 'might', 'something', 'anything',
        'everything', 'nothing', 'always', 'never', 'sometimes', 'often',

        // Common prepositions and conjunctions
        'through', 'between', 'under', 'during', 'without', 'within', 'along',
        'across', 'behind', 'beyond', 'since', 'until', 'because', 'however',
        'although', 'though', 'unless', 'whether',

        // Time-related words
        'time', 'times', 'year', 'years', 'today', 'days', 'week', 'month',

        // Common website/article words
        'click', 'here', 'page', 'site', 'website', 'article', 'post', 'content',
        'information', 'learn', 'check', 'sure', 'start', 'include', 'includes',
        'including', 'example', 'examples', 'following', 'below', 'above',

        // Possessives and determiners
        'those', 'whose', 'itself', 'myself', 'yourself', 'himself', 'herself',
        'ourselves', 'themselves', 'anyone', 'someone', 'everyone', 'nobody',
    ];

    $words = preg_split('/\s+/', strtolower($content));

    // Filter: must be > 3 chars, alphanumeric only, not a stop word, not a number
    $words = array_filter($words, function($w) use ($stopWords) {
        $w = preg_replace('/[^a-z]/', '', $w); // Remove non-letters
        return strlen($w) > 3 &&
               !in_array($w, $stopWords) &&
               !is_numeric($w) &&
               !preg_match('/^\d+$/', $w);
    });

    // Re-clean words after filtering
    $words = array_map(function($w) {
        return preg_replace('/[^a-z]/', '', $w);
    }, $words);
    $words = array_filter($words); // Remove empty strings

    $wordCount = count($words);
    if ($wordCount === 0) {
        return [
            'topKeywords' => [],
            'maxDensity' => 0,
            'isStuffed' => false
        ];
    }

    $frequency = array_count_values($words);
    arsort($frequency);

    $topKeywords = array_slice($frequency, 0, 5, true);
    $topWithDensity = [];

    foreach ($topKeywords as $word => $count) {
        $density = round(($count / $wordCount) * 100, 2);
        $topWithDensity[] = [
            'word' => $word,
            'count' => $count,
            'density' => $density
        ];
    }

    $maxDensity = !empty($topWithDensity) ? $topWithDensity[0]['density'] : 0;

    // Keyword stuffing detection - more nuanced approach:
    // - Single keyword > 5% is suspicious (raised from 3%)
    // - OR top 3 keywords combined > 12% is suspicious
    // - Short articles (< 300 words after filtering) get more lenient thresholds
    $isStuffed = false;

    if ($wordCount < 300) {
        // Short articles: higher threshold (natural repetition is common)
        $isStuffed = $maxDensity > 7;
    } else {
        // Normal articles
        $isStuffed = $maxDensity > 5;

        // Also check if top 3 keywords are too concentrated
        if (!$isStuffed && count($topWithDensity) >= 3) {
            $top3Density = $topWithDensity[0]['density'] +
                          $topWithDensity[1]['density'] +
                          $topWithDensity[2]['density'];
            $isStuffed = $top3Density > 12;
        }
    }

    return [
        'topKeywords' => $topWithDensity,
        'maxDensity' => $maxDensity,
        'isStuffed' => $isStuffed
    ];
}

// ============================================
// TRUST & AUTHORITY HELPER FUNCTIONS
// ============================================

function detectSchemaMarkup($dom, $xpath, $rawHtml = '') {
    $schemas = [];

    // FIRST: Use raw HTML regex for most reliable detection
    if (!empty($rawHtml)) {
        // JSON-LD detection - try multiple patterns to handle different HTML formatting
        $jsonLdPatterns = [
            // Standard format: type="application/ld+json"
            '/<script[^>]+type\s*=\s*["\']application\/ld\+json["\'][^>]*>([\s\S]*?)<\/script>/i',
            // Attribute order might vary
            '/<script[^>]*application\/ld\+json[^>]*>([\s\S]*?)<\/script>/i',
        ];

        $foundJsonLd = false;
        foreach ($jsonLdPatterns as $pattern) {
            if (preg_match_all($pattern, $rawHtml, $matches)) {
                $foundJsonLd = true;
                $schemas[] = 'JSON-LD';
                foreach ($matches[1] as $jsonContent) {
                    // Check for schema types
                    if (stripos($jsonContent, 'Article') !== false) $schemas[] = 'Article Schema';
                    if (stripos($jsonContent, 'FAQPage') !== false) $schemas[] = 'FAQ Schema';
                    if (stripos($jsonContent, 'HowTo') !== false) $schemas[] = 'HowTo Schema';
                    if (stripos($jsonContent, 'Review') !== false) $schemas[] = 'Review Schema';
                    if (stripos($jsonContent, 'Organization') !== false) $schemas[] = 'Organization Schema';
                    if (stripos($jsonContent, 'Person') !== false) $schemas[] = 'Person Schema';
                    if (stripos($jsonContent, 'BreadcrumbList') !== false) $schemas[] = 'Breadcrumb Schema';
                    if (stripos($jsonContent, 'WebPage') !== false) $schemas[] = 'WebPage Schema';
                    if (stripos($jsonContent, 'NewsArticle') !== false) $schemas[] = 'NewsArticle Schema';
                    if (stripos($jsonContent, 'BlogPosting') !== false) $schemas[] = 'BlogPosting Schema';
                    if (stripos($jsonContent, 'ImageObject') !== false) $schemas[] = 'ImageObject Schema';
                    if (stripos($jsonContent, 'VideoObject') !== false) $schemas[] = 'VideoObject Schema';
                }
                break; // Stop after first successful pattern
            }
        }

        // If no JSON-LD found yet, check if the text exists at all
        if (!$foundJsonLd && stripos($rawHtml, 'ld+json') !== false) {
            $schemas[] = 'JSON-LD';
            // Try to find schema types even without proper script extraction
            if (stripos($rawHtml, '"@type":"Article"') !== false || stripos($rawHtml, '"@type": "Article"') !== false) {
                $schemas[] = 'Article Schema';
            }
            if (stripos($rawHtml, '"@type":"NewsArticle"') !== false || stripos($rawHtml, '"@type": "NewsArticle"') !== false) {
                $schemas[] = 'NewsArticle Schema';
            }
            if (stripos($rawHtml, '"@type":"WebPage"') !== false || stripos($rawHtml, '"@type": "WebPage"') !== false) {
                $schemas[] = 'WebPage Schema';
            }
        }

        // Open Graph via regex - try multiple patterns
        if (preg_match('/<meta[^>]+property\s*=\s*["\']og:/i', $rawHtml) ||
            preg_match('/<meta[^>]+content[^>]+property\s*=\s*["\']og:/i', $rawHtml)) {
            $schemas[] = 'Open Graph';
        }

        // Twitter Cards via regex - try multiple patterns
        if (preg_match('/<meta[^>]+name\s*=\s*["\']twitter:/i', $rawHtml) ||
            preg_match('/<meta[^>]+content[^>]+name\s*=\s*["\']twitter:/i', $rawHtml)) {
            $schemas[] = 'Twitter Cards';
        }

        // Microdata via regex
        if (preg_match('/\sitemscope/i', $rawHtml)) {
            $schemas[] = 'Microdata';
        }

        // RDFa via regex
        if (preg_match('/\stypeof\s*=\s*["\'][^"\']+["\']/i', $rawHtml)) {
            $schemas[] = 'RDFa';
        }
    }

    // FALLBACK: XPath queries if raw HTML didn't find anything
    if (empty($schemas)) {
        // JSON-LD - try multiple query approaches
        $jsonLd = $xpath->query('//script[@type="application/ld+json"]');

        // Also try without namespace issues
        if ($jsonLd->length === 0) {
            $scripts = $xpath->query('//script');
            foreach ($scripts as $script) {
                $type = $script->getAttribute('type');
                if (stripos($type, 'ld+json') !== false) {
                    $schemas[] = 'JSON-LD';
                    $content = $script->textContent;
                    if (stripos($content, 'Article') !== false) $schemas[] = 'Article Schema';
                    if (stripos($content, 'FAQPage') !== false) $schemas[] = 'FAQ Schema';
                    if (stripos($content, 'HowTo') !== false) $schemas[] = 'HowTo Schema';
                    if (stripos($content, 'Review') !== false) $schemas[] = 'Review Schema';
                    if (stripos($content, 'Organization') !== false) $schemas[] = 'Organization Schema';
                    if (stripos($content, 'Person') !== false) $schemas[] = 'Person Schema';
                    if (stripos($content, 'BreadcrumbList') !== false) $schemas[] = 'Breadcrumb Schema';
                    if (stripos($content, 'WebPage') !== false) $schemas[] = 'WebPage Schema';
                    if (stripos($content, 'NewsArticle') !== false) $schemas[] = 'NewsArticle Schema';
                    if (stripos($content, 'BlogPosting') !== false) $schemas[] = 'BlogPosting Schema';
                }
            }
        } else {
            $schemas[] = 'JSON-LD';
            foreach ($jsonLd as $script) {
                $content = $script->textContent;
                if (stripos($content, 'Article') !== false) $schemas[] = 'Article Schema';
                if (stripos($content, 'FAQPage') !== false) $schemas[] = 'FAQ Schema';
                if (stripos($content, 'HowTo') !== false) $schemas[] = 'HowTo Schema';
                if (stripos($content, 'Review') !== false) $schemas[] = 'Review Schema';
                if (stripos($content, 'Organization') !== false) $schemas[] = 'Organization Schema';
                if (stripos($content, 'Person') !== false) $schemas[] = 'Person Schema';
                if (stripos($content, 'BreadcrumbList') !== false) $schemas[] = 'Breadcrumb Schema';
                if (stripos($content, 'WebPage') !== false) $schemas[] = 'WebPage Schema';
                if (stripos($content, 'NewsArticle') !== false) $schemas[] = 'NewsArticle Schema';
                if (stripos($content, 'BlogPosting') !== false) $schemas[] = 'BlogPosting Schema';
            }
        }

        // Microdata
        $microdata = $xpath->query('//*[@itemscope]');
        if ($microdata->length > 0) {
            $schemas[] = 'Microdata';
        }

        // RDFa
        $rdfa = $xpath->query('//*[@typeof]');
        if ($rdfa->length > 0) {
            $schemas[] = 'RDFa';
        }

        // Open Graph - try multiple approaches
        $og = $xpath->query('//meta[starts-with(@property, "og:")]');
        if ($og->length === 0) {
            $metas = $xpath->query('//meta[@property]');
            foreach ($metas as $meta) {
                $prop = $meta->getAttribute('property');
                if (strpos($prop, 'og:') === 0) {
                    $schemas[] = 'Open Graph';
                    break;
                }
            }
        } else {
            $schemas[] = 'Open Graph';
        }

        // Twitter Cards - try multiple approaches
        $twitter = $xpath->query('//meta[starts-with(@name, "twitter:")]');
        if ($twitter->length === 0) {
            $metas = $xpath->query('//meta[@name]');
            foreach ($metas as $meta) {
                $name = $meta->getAttribute('name');
                if (strpos($name, 'twitter:') === 0) {
                    $schemas[] = 'Twitter Cards';
                    break;
                }
            }
        } else {
            $schemas[] = 'Twitter Cards';
        }
    }

    // Use array_values to reset keys and ensure JSON encodes as array, not object
    $uniqueSchemas = array_values(array_unique($schemas));

    return [
        'hasSchema' => count($uniqueSchemas) > 0,
        'types' => $uniqueSchemas,
        'count' => count($uniqueSchemas)
    ];
}

function detectContactInfo($dom, $xpath, $content) {
    $info = [
        'hasEmail' => false,
        'hasPhone' => false,
        'hasAddress' => false,
        'hasContactPage' => false
    ];

    // Email detection
    if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $content)) {
        $info['hasEmail'] = true;
    }
    $emailLinks = $xpath->query('//a[starts-with(@href, "mailto:")]');
    if ($emailLinks->length > 0) {
        $info['hasEmail'] = true;
    }

    // Phone detection
    if (preg_match('/(\+?1?[-.\s]?)?\(?\d{3}\)?[-.\s]?\d{3}[-.\s]?\d{4}/', $content)) {
        $info['hasPhone'] = true;
    }
    $phoneLinks = $xpath->query('//a[starts-with(@href, "tel:")]');
    if ($phoneLinks->length > 0) {
        $info['hasPhone'] = true;
    }

    // Address detection (look for schema)
    $address = $xpath->query('//*[@itemprop="address"] | //*[@itemtype="http://schema.org/PostalAddress"]');
    if ($address->length > 0) {
        $info['hasAddress'] = true;
    }

    // Contact page link
    $contactLinks = $xpath->query('//a[contains(translate(@href, "CONTACT", "contact"), "contact")]');
    if ($contactLinks->length > 0) {
        $info['hasContactPage'] = true;
    }

    return $info;
}

function detectSocialProof($dom, $xpath) {
    $proof = [
        'hasComments' => false,
        'commentCount' => 0,
        'hasShareButtons' => false,
        'hasSocialLinks' => false
    ];

    // Comments section - look for actual comment containers OR comment forms
    $commentPatterns = [
        // Comment containers
        '//*[contains(@class, "comments-area")]',
        '//*[contains(@class, "comment-list")]',
        '//*[contains(@class, "comments-section")]',
        '//*[contains(@class, "post-comments")]',
        '//*[contains(@id, "comments")]',
        '//*[contains(@id, "comment-section")]',
        '//ol[contains(@class, "comment")]',
        '//ul[contains(@class, "comment")]',
        // Third-party comment systems
        '//*[contains(@id, "disqus_thread")]',
        '//*[contains(@class, "disqus")]',
        '//*[contains(@id, "fb-comments")]',
        '//*[contains(@class, "fb-comments")]',
        '//*[contains(@class, "livefyre")]',
        '//*[contains(@class, "spot-im")]',
        // WordPress comment forms (even if no comments yet, shows comments are enabled)
        '//form[contains(@id, "commentform")]',
        '//form[contains(@class, "comment-form")]',
        '//form[@action and contains(@action, "wp-comments")]',
        '//*[contains(@id, "respond")]',
        '//*[contains(@class, "comment-respond")]',
        // Comment form elements
        '//textarea[@id="comment"]',
        '//textarea[@name="comment"]',
        '//input[@id="author" and @name="author"]', // WordPress comment author field
        // "Leave a Reply" or similar headings
        '//*[contains(@id, "reply-title")]',
        '//h3[contains(translate(., "LEAVE A REPLY", "leave a reply"), "leave a reply")]',
        '//h3[contains(translate(., "LEAVE A COMMENT", "leave a comment"), "leave a comment")]',
        '//h4[contains(translate(., "LEAVE A REPLY", "leave a reply"), "leave a reply")]',
    ];
    foreach ($commentPatterns as $pattern) {
        $comments = $xpath->query($pattern);
        if ($comments->length > 0) {
            $proof['hasComments'] = true;
            break;
        }
    }

    // Try to count actual comments if comments section exists
    if ($proof['hasComments']) {
        $commentCountPatterns = [
            '//li[contains(@class, "comment")]',
            '//article[contains(@class, "comment")]',
            '//*[contains(@class, "comment-body")]',
            '//*[contains(@class, "single-comment")]',
        ];
        foreach ($commentCountPatterns as $pattern) {
            $commentElements = $xpath->query($pattern);
            if ($commentElements->length > 0) {
                $proof['commentCount'] = $commentElements->length;
                break;
            }
        }
    }

    // Share buttons - be more specific to avoid false positives
    // Look for actual share button containers or known share plugins
    $sharePatterns = [
        '//*[contains(@class, "share-buttons")]',
        '//*[contains(@class, "social-share")]',
        '//*[contains(@class, "sharing-buttons")]',
        '//*[contains(@class, "post-share")]',
        '//*[contains(@class, "entry-share")]',
        '//*[contains(@class, "addthis")]',
        '//*[contains(@class, "sharethis")]',
        '//*[contains(@class, "sharedaddy")]', // WordPress Jetpack
        '//*[contains(@class, "ssba")]', // Simple Share Buttons
        '//*[contains(@class, "heateor")]', // Sassy Social Share
        '//*[contains(@class, "supsystic-social")]', // Supsystic
        '//*[contains(@class, "mashsb")]', // MashShare
        '//*[contains(@class, "dpsp")]', // Social Pug
        '//*[contains(@class, "sd-sharing")]', // Jetpack
        '//a[contains(@href, "facebook.com/sharer")]',
        '//a[contains(@href, "twitter.com/intent/tweet")]',
        '//a[contains(@href, "pinterest.com/pin/create")]',
        '//a[contains(@href, "linkedin.com/shareArticle")]',
    ];
    foreach ($sharePatterns as $pattern) {
        $shares = $xpath->query($pattern);
        if ($shares->length > 0) {
            $proof['hasShareButtons'] = true;
            break;
        }
    }

    // Social media links (to the site's own social profiles, not share links)
    // These are typically in header/footer linking to the site's social accounts
    $socialLinks = $xpath->query('//a[contains(@href, "twitter.com/") or contains(@href, "facebook.com/") or contains(@href, "linkedin.com/") or contains(@href, "instagram.com/") or contains(@href, "x.com/") or contains(@href, "youtube.com/") or contains(@href, "tiktok.com/")]');
    // Filter out share intent links (those are share buttons, not profile links)
    $profileLinkCount = 0;
    foreach ($socialLinks as $link) {
        $href = $link->getAttribute('href');
        // Skip share intent URLs
        if (strpos($href, '/sharer') !== false ||
            strpos($href, '/intent/') !== false ||
            strpos($href, '/share') !== false ||
            strpos($href, 'pin/create') !== false) {
            continue;
        }
        $profileLinkCount++;
    }
    $proof['hasSocialLinks'] = $profileLinkCount > 0;

    return $proof;
}

function detectAuthorDetails($dom, $xpath) {
    $details = [
        'hasAuthor' => false,
        'hasBio' => false,
        'hasImage' => false,
        'hasSocialLinks' => false,
        'hasCredentials' => false,
        'authorName' => null,
        'score' => 0,
        'source' => null // Debug: what triggered detection
    ];

    // 1. Check JSON-LD schema for author info - ONLY in Article types
    $jsonLd = $xpath->query('//script[@type="application/ld+json"]');
    foreach ($jsonLd as $script) {
        $content = $script->textContent;
        $data = @json_decode($content, true);
        if ($data) {
            $items = isset($data['@graph']) ? $data['@graph'] : [$data];
            foreach ($items as $item) {
                // Only check Article types, not WebPage, WebSite, etc.
                $type = $item['@type'] ?? '';
                if (!in_array($type, ['Article', 'NewsArticle', 'BlogPosting', 'TechArticle', 'ScholarlyArticle', 'Recipe'])) {
                    continue;
                }

                if (isset($item['author']) && !empty($item['author'])) {
                    $details['hasAuthor'] = true;
                    $details['source'] = 'json-ld';
                    $author = $item['author'];
                    if (is_array($author) && isset($author[0])) {
                        $author = $author[0];
                    }
                    if (is_array($author)) {
                        if (isset($author['name'])) {
                            $details['authorName'] = $author['name'];
                        }
                        if (isset($author['image'])) {
                            $details['hasImage'] = true;
                        }
                        if (isset($author['description']) && strlen($author['description']) > 50) {
                            $details['hasBio'] = true;
                        }
                        if (isset($author['sameAs']) && is_array($author['sameAs'])) {
                            $details['hasSocialLinks'] = true;
                        }
                    } elseif (is_string($author)) {
                        $details['authorName'] = $author;
                    }
                    break 2;
                }
            }
        }
    }

    // 2. Check meta tag for author
    if (!$details['hasAuthor']) {
        $metaAuthor = $xpath->query('//meta[@name="author"]/@content');
        if ($metaAuthor->length > 0) {
            $authorName = trim($metaAuthor->item(0)->nodeValue);
            if (!empty($authorName) && strlen($authorName) < 100) {
                $details['hasAuthor'] = true;
                $details['authorName'] = $authorName;
                $details['source'] = 'meta-tag';
            }
        }
    }

    // 3. Check for visible author box/bio section - ALWAYS check for bio/image even if author found via schema
    $authorBoxPatterns = [
        '//*[contains(@class, "author-box")]',
        '//*[contains(@class, "author-bio")]',
        '//*[contains(@class, "about-author")]',
        '//*[contains(@class, "post-author-box")]',
        '//*[contains(@class, "author-info")]',
        '//*[contains(@class, "entry-author")]',
        '//*[contains(@class, "byline-author")]',
        '//*[contains(@class, "author-description")]',
        '//*[contains(@class, "author-details")]',
        '//*[contains(@class, "author-card")]',
        '//*[contains(@class, "author-profile")]',
        '//*[contains(@class, "post-author")]',
        '//*[@itemprop="author"]',
        // Look for "About [Name]" headings which often indicate author bio sections
        '//h3[starts-with(translate(., "ABOUT", "about"), "about ")]/..',
        '//h4[starts-with(translate(., "ABOUT", "about"), "about ")]/..',
        '//h5[starts-with(translate(., "ABOUT", "about"), "about ")]/..',
    ];

    foreach ($authorBoxPatterns as $pattern) {
        $authorBox = $xpath->query($pattern);
        if ($authorBox->length > 0) {
            $node = $authorBox->item(0);
            $text = trim($node->textContent);

            // Must have reasonable length (not empty, not too long)
            if (strlen($text) > 10 && strlen($text) < 2000) {
                // If we don't have author yet, set it from author box
                if (!$details['hasAuthor']) {
                    $details['hasAuthor'] = true;
                    $details['source'] = 'author-box';
                }

                // Check for bio (substantial text content > 100 chars)
                if (!$details['hasBio'] && strlen($text) > 100) {
                    $details['hasBio'] = true;
                }

                // Check for author image - expanded patterns
                if (!$details['hasImage']) {
                    $imgPatterns = [
                        './/img[contains(@src, "gravatar")]',
                        './/img[contains(@src, "avatar")]',
                        './/img[contains(@class, "avatar")]',
                        './/img[contains(@class, "gravatar")]',
                        './/img[contains(@class, "author")]',
                        './/img[contains(@class, "photo")]',
                        './/img[contains(@class, "profile")]',
                        './/img[contains(@alt, "author")]',
                        './/img[contains(@alt, "avatar")]',
                        './/img[@itemprop="image"]',
                        './/img', // Any image within author box is likely author image
                    ];
                    foreach ($imgPatterns as $imgPattern) {
                        $img = $xpath->query($imgPattern, $node);
                        if ($img->length > 0) {
                            // Verify it's not a tiny icon (like social media icons)
                            $imgNode = $img->item(0);
                            $imgSrc = $imgNode->getAttribute('src');
                            $imgWidth = $imgNode->getAttribute('width');
                            // Skip very small images (likely icons)
                            if (!$imgWidth || intval($imgWidth) >= 40) {
                                // Also skip common icon patterns
                                if (!preg_match('/(icon|logo|badge|button|share|social)/i', $imgSrc)) {
                                    $details['hasImage'] = true;
                                    break;
                                }
                            }
                        }
                    }
                }

                // Check for social links
                if (!$details['hasSocialLinks']) {
                    $social = $xpath->query('.//a[contains(@href, "twitter.com/") or contains(@href, "linkedin.com/") or contains(@href, "x.com/") or contains(@href, "facebook.com/") or contains(@href, "instagram.com/")]', $node);
                    if ($social->length > 0) {
                        $details['hasSocialLinks'] = true;
                    }
                }

                // Try to extract author name from heading if not already set
                if (!$details['authorName']) {
                    $headings = $xpath->query('.//h3 | .//h4 | .//h5 | .//strong', $node);
                    foreach ($headings as $heading) {
                        $headingText = trim($heading->textContent);
                        // Look for "About [Name]" pattern
                        if (preg_match('/^about\s+(.+)$/i', $headingText, $matches)) {
                            $details['authorName'] = trim($matches[1]);
                            break;
                        }
                    }
                }

                // If we found substantial info, no need to check more patterns
                if ($details['hasBio'] && $details['hasImage']) {
                    break;
                }
            }
        }
    }

    // 4. Fallback: Check for gravatar/avatar images anywhere in article footer area
    if (!$details['hasImage']) {
        $gravatarPatterns = [
            '//img[contains(@src, "gravatar.com")]',
            '//img[contains(@src, "secure.gravatar.com")]',
            '//img[contains(@class, "avatar")]',
            '//img[contains(@class, "wp-post-author")]',
        ];
        foreach ($gravatarPatterns as $pattern) {
            $gravatar = $xpath->query($pattern);
            if ($gravatar->length > 0) {
                $details['hasImage'] = true;
                break;
            }
        }
    }

    // Calculate score (0-5) based on what's found
    $score = 0;
    if ($details['hasAuthor']) $score++;
    if ($details['hasBio']) $score++;
    if ($details['hasImage']) $score++;
    if ($details['hasSocialLinks']) $score++;
    if ($details['hasCredentials']) $score++;

    $details['score'] = $score;

    return $details;
}

function countAuthoritativeLinks($xpath) {
    $authDomains = ['.edu', '.gov', '.org', 'wikipedia.org', 'ncbi.nlm.nih.gov', 'pubmed', 'scholar.google', 'nature.com', 'sciencedirect', 'springer', 'wiley'];

    $links = $xpath->query('//a[@href]');
    $authCount = 0;
    $authLinks = [];

    foreach ($links as $link) {
        $href = $link->getAttribute('href');
        foreach ($authDomains as $domain) {
            if (stripos($href, $domain) !== false) {
                $authCount++;
                $authLinks[] = $href;
                break;
            }
        }
    }

    return [
        'count' => $authCount,
        'hasAuthoritativeLinks' => $authCount > 0,
        'links' => array_slice($authLinks, 0, 5) // First 5 only
    ];
}

/**
 * Detect affiliate links and affiliate disclosure on the page
 * Returns info about affiliate presence and disclosure status
 */
function detectAffiliateLinks($dom, $xpath, $rawHtml = '') {
    $result = [
        'hasAffiliateLinks' => false,
        'affiliateLinkCount' => 0,
        'affiliateNetworks' => [],
        'hasDisclosure' => false,
        'disclosurePosition' => null, // 'before_content', 'after_content', 'footer', 'sidebar'
        'disclosureText' => null
    ];

    // Common affiliate link patterns
    $affiliatePatterns = [
        // Amazon Associates
        'amazon' => '/amazon\.[a-z.]+\/.*[?&]tag=/i',
        'amzn' => '/amzn\.to\//i',
        // ShareASale
        'shareasale' => '/shareasale\.com/i',
        // Commission Junction / CJ
        'cj' => '/\b(cj|commission[-_]?junction|anrdoezrs|kqzyfj|dpbolvw|jdoqocy|tkqlhce)\.(com|net)/i',
        // ClickBank
        'clickbank' => '/clickbank\.(com|net)|hop\.clickbank/i',
        // Impact / Impact Radius
        'impact' => '/impact\.com|impactradius\.com|goto\.target\.com/i',
        // Rakuten / LinkShare
        'rakuten' => '/rakuten\.com|linksynergy\.com|click\.linksynergy/i',
        // Awin
        'awin' => '/awin1\.com|zanox\.com/i',
        // PartnerStack
        'partnerstack' => '/partnerstack\.com/i',
        // FlexOffers
        'flexoffers' => '/flexoffers\.com/i',
        // Refersion
        'refersion' => '/refersion\.com/i',
        // Generic affiliate parameters
        'generic_ref' => '/[?&](ref|affiliate|aff|partner|tracking)[-_]?id=/i',
        'generic_utm' => '/[?&]utm_source=affiliate/i',
        // Skimlinks
        'skimlinks' => '/go\.skimresources\.com|redirectingat\.com/i',
        // VigLink
        'viglink' => '/viglink\.com|redirect\.viglink/i',
        // RewardStyle / LTK
        'rewardstyle' => '/rstyle\.me|liketoknow\.it|shopstyle\.com/i',
    ];

    $links = $xpath->query('//a[@href]');
    $detectedNetworks = [];

    foreach ($links as $link) {
        $href = $link->getAttribute('href');
        $rel = $link->getAttribute('rel');

        // Check if link has rel="sponsored" or rel="nofollow" with affiliate indicators
        $hasSponsored = stripos($rel, 'sponsored') !== false;

        foreach ($affiliatePatterns as $network => $pattern) {
            if (preg_match($pattern, $href)) {
                $result['hasAffiliateLinks'] = true;
                $result['affiliateLinkCount']++;
                if (!in_array($network, $detectedNetworks)) {
                    $detectedNetworks[] = $network;
                }
                break; // Don't double-count same link
            }
        }
    }

    $result['affiliateNetworks'] = $detectedNetworks;

    // If affiliate links found, check for disclosure
    if ($result['hasAffiliateLinks']) {
        $result = array_merge($result, detectAffiliateDisclosure($dom, $xpath, $rawHtml));
    }

    return $result;
}

/**
 * Detect affiliate disclosure and its position relative to content
 */
function detectAffiliateDisclosure($dom, $xpath, $rawHtml = '') {
    $result = [
        'hasDisclosure' => false,
        'disclosurePosition' => null,
        'disclosureText' => null
    ];

    // Common disclosure phrases
    $disclosurePatterns = [
        'affiliate\s+(link|commission|disclosure|partner)',
        'commission\s+at\s+no\s+(extra|additional)\s+cost',
        'earn\s+(a\s+)?commission',
        'compensated\s+(for|through)\s+(purchases|clicks|referrals)',
        'contains?\s+affiliate\s+links?',
        'may\s+(contain|include|use)\s+affiliate',
        'paid\s+partnership',
        'sponsored\s+(content|post|links?)',
        'material\s+connection',
        'ftc\s+disclosure',
        'this\s+post\s+(may\s+)?(contains?|includes?)\s+affiliate',
        'as\s+an?\s+amazon\s+associate',
        'participant\s+in\s+(the\s+)?amazon\s+(services\s+)?associate',
        'affiliate\s+advertising\s+program',
        'advertising\s+fees?\s+by\s+(advertising|linking)',
        'we\s+may\s+(receive|earn|get)\s+(a\s+)?(small\s+)?commission',
        'at\s+no\s+(additional|extra)\s+cost\s+to\s+you',
    ];

    $combinedPattern = '/(' . implode('|', $disclosurePatterns) . ')/i';

    // Look for disclosure in specific areas
    $disclosureAreas = [
        // Before content - check header, intro areas
        'before_content' => [
            '//article//header//*',
            '//*[contains(@class, "entry-header")]//*',
            '//*[contains(@class, "post-header")]//*',
            '//*[contains(@class, "disclosure")]',
            '//*[contains(@class, "affiliate-disclosure")]',
            '//*[contains(@class, "ftc")]',
            '//*[contains(@id, "disclosure")]',
            '//article/p[position() <= 3]', // First 3 paragraphs of article
            '//*[contains(@class, "intro")]//*',
            '//*[contains(@class, "entry-content")]/p[position() <= 2]',
        ],
        // After content - end of article
        'after_content' => [
            '//article//footer//*',
            '//*[contains(@class, "entry-footer")]//*',
            '//*[contains(@class, "post-footer")]//*',
            '//*[contains(@class, "entry-content")]/p[position() > last() - 3]',
        ],
        // Footer area
        'footer' => [
            '//footer//*',
            '//*[contains(@class, "site-footer")]//*',
            '//*[contains(@class, "footer-widgets")]//*',
            '//*[@id="footer"]//*',
        ],
        // Sidebar
        'sidebar' => [
            '//*[contains(@class, "sidebar")]//*',
            '//*[contains(@class, "widget")]//*',
            '//*[@id="sidebar"]//*',
            '//aside//*',
        ],
    ];

    foreach ($disclosureAreas as $position => $xpathQueries) {
        foreach ($xpathQueries as $query) {
            $nodes = $xpath->query($query);
            foreach ($nodes as $node) {
                $text = trim($node->textContent);
                if (strlen($text) > 10 && strlen($text) < 2000 && preg_match($combinedPattern, $text, $matches)) {
                    $result['hasDisclosure'] = true;
                    $result['disclosurePosition'] = $position;
                    // Get a snippet of the disclosure text (first 200 chars)
                    $result['disclosureText'] = substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 200);
                    return $result;
                }
            }
        }
    }

    // Fallback: check raw HTML for disclosure text anywhere
    if (!$result['hasDisclosure'] && preg_match($combinedPattern, $rawHtml, $matches)) {
        $result['hasDisclosure'] = true;
        $result['disclosurePosition'] = 'unknown';
        $result['disclosureText'] = $matches[0];
    }

    return $result;
}

function detectAdDensity($dom, $xpath, $rawHtml = '') {
    // Only count ACTUAL display ads, not affiliate links in content
    // Affiliate links are a form of monetization but not intrusive ads
    $adPatterns = [
        // Google Ads - actual ad units
        '//ins[@class="adsbygoogle"]',
        '//iframe[contains(@src, "doubleclick.net")]',
        '//iframe[contains(@src, "googlesyndication.com")]',

        // Ad containers with specific naming (not just "ad" anywhere)
        '//*[starts-with(@class, "ad-") or contains(@class, " ad-")]',
        '//*[starts-with(@id, "ad-") or contains(@id, "_ad_") or contains(@id, "-ad-")]',
        '//*[contains(@class, "ad-slot")]',
        '//*[contains(@class, "ad-container")]',
        '//*[contains(@class, "ad-wrapper")]',
        '//*[contains(@class, "ad-unit")]',
        '//*[contains(@class, "ad-banner")]',
        '//*[contains(@class, "ad-leaderboard")]',

        // Google Publisher Tags
        '//*[contains(@class, "dfp-ad")]',
        '//*[contains(@class, "gpt-ad")]',
        '//*[starts-with(@id, "div-gpt-ad")]',
        '//*[@data-ad-slot]',
        '//*[@data-google-query-id]',

        // Major ad networks - actual ad containers
        '//*[contains(@class, "mv-ad")]', // Mediavine
        '//*[contains(@class, "adthrive-ad")]', // AdThrive
        '//*[contains(@class, "ezoic-ad")]', // Ezoic
        '//*[contains(@class, "carbonad")]', // Carbon
        '//*[@id="carbonads"]',

        // Outbrain/Taboola recommendation widgets
        '//*[contains(@class, "OUTBRAIN")]',
        '//*[contains(@class, "taboola")]',
        '//*[contains(@id, "taboola-")]',

        // Explicit advertisement labels
        '//*[@aria-label="Advertisement"]',
        '//*[@role="complementary"][contains(@class, "advertisement")]',
    ];

    // Use a set to track unique elements and avoid double-counting
    $adElements = [];
    foreach ($adPatterns as $pattern) {
        $ads = @$xpath->query($pattern); // Suppress warnings for invalid XPath
        if ($ads && $ads->length > 0) {
            foreach ($ads as $ad) {
                $hash = spl_object_hash($ad);
                $adElements[$hash] = true;
            }
        }
    }

    $adCount = count($adElements);

    // Check raw HTML for ad SCRIPTS only (not affiliate links)
    // We only look for presence of ad network scripts, not count individual matches
    if (!empty($rawHtml) && $adCount === 0) {
        $adNetworkPatterns = [
            // Google AdSense script
            '/adsbygoogle\.js/i',
            '/pagead2\.googlesyndication\.com/i',

            // Major ad networks
            '/cdn\.mediavine\.com/i',
            '/ads\.adthrive\.com/i',
            '/ezojs\.com/i',
            '/cdn\.carbonads\.com/i',
            '/outbrain\.com\/outbrain\.js/i',
            '/cdn\.taboola\.com/i',
        ];

        foreach ($adNetworkPatterns as $pattern) {
            if (preg_match($pattern, $rawHtml)) {
                // If ad network script found but no DOM elements, estimate 2-4 ads
                $adCount = max($adCount, 3);
                break;
            }
        }
    }

    // Calculate density
    $density = 'none';
    if ($adCount === 0) {
        $density = 'none';
    } elseif ($adCount > 10) {
        $density = 'high';
    } elseif ($adCount > 5) {
        $density = 'medium';
    } else {
        $density = 'low';
    }

    return [
        'count' => $adCount,
        'density' => $density,
        'isExcessive' => $density === 'high'
    ];
}

function detectLastUpdated($dom, $xpath, $rawHtml = '') {
    $result = [
        'hasLastUpdated' => false,
        'date' => null,
        'source' => null, // 'schema', 'visible', or 'both'
        'hasVisibleDate' => false,
        'hasSchemaDate' => false
    ];

    // 1. Check for SCHEMA/META dates (not visible to users)
    $schemaDate = null;

    // JSON-LD dateModified
    if (!empty($rawHtml) && preg_match('/"dateModified"\s*:\s*"([^"]+)"/i', $rawHtml, $matches)) {
        $schemaDate = $matches[1];
        $result['hasSchemaDate'] = true;
    }

    // Meta tag article:modified_time
    if (!$schemaDate) {
        $metaModified = $xpath->query('//meta[@property="article:modified_time"]/@content');
        if ($metaModified->length > 0) {
            $schemaDate = trim($metaModified->item(0)->nodeValue);
            $result['hasSchemaDate'] = true;
        }
    }

    // 2. Check for VISIBLE dates (what users can see)
    $visibleDate = null;

    // itemprop="dateModified" with visible text
    $dateModifiedElements = $xpath->query('//*[@itemprop="dateModified"]');
    foreach ($dateModifiedElements as $el) {
        $visibleText = trim($el->textContent);
        if (!empty($visibleText) && strlen($visibleText) > 3 && strlen($visibleText) < 100) {
            $visibleDate = $el->getAttribute('content') ?: $el->getAttribute('datetime') ?: $visibleText;
            $result['hasVisibleDate'] = true;
            break;
        }
    }

    // Check for visible "updated" or "modified" text in article header/meta areas
    if (!$visibleDate) {
        $visiblePatterns = [
            '//*[contains(@class, "last-updated")]',
            '//*[contains(@class, "date-updated")]',
            '//*[contains(@class, "updated-date")]',
            '//*[contains(@class, "modified-date")]',
            '//article//header//*[contains(@class, "updated")]',
            '//*[contains(@class, "post-meta")]//*[contains(@class, "updated")]',
            '//*[contains(@class, "entry-meta")]//*[contains(@class, "modified")]',
        ];

        foreach ($visiblePatterns as $pattern) {
            $nodes = $xpath->query($pattern);
            if ($nodes->length > 0) {
                $visibleText = trim($nodes->item(0)->textContent);
                if (!empty($visibleText) && strlen($visibleText) > 3 && strlen($visibleText) < 100) {
                    $visibleDate = $visibleText;
                    $result['hasVisibleDate'] = true;
                    break;
                }
            }
        }
    }

    // 3. Combine results
    $result['hasLastUpdated'] = $result['hasSchemaDate'] || $result['hasVisibleDate'];

    if ($result['hasVisibleDate'] && $result['hasSchemaDate']) {
        $result['source'] = 'both';
        $result['date'] = $schemaDate; // Prefer schema for the date value
    } elseif ($result['hasVisibleDate']) {
        $result['source'] = 'visible';
        $result['date'] = $visibleDate;
    } elseif ($result['hasSchemaDate']) {
        $result['source'] = 'schema';
        $result['date'] = $schemaDate;
    }

    return $result;
}

/**
 * Detect if the page is a product page or article
 * Uses weighted signals to determine page type with confidence score
 */
function detectPageType($dom, $xpath, $url, $rawHtml, $wordCount = 0, $hasAuthor = false) {
    // Use separate scores for article and product signals
    // Positive = product, Negative = article
    // Final determination based on which has stronger signals
    $productScore = 0;
    $articleScore = 0;
    $signals = [];

    // === ARTICLE SIGNALS (positive articleScore) ===

    // Article/BlogPosting Schema (+40) - strong article indicator
    if (preg_match('/"@type"\s*:\s*"(Article|NewsArticle|BlogPosting|TechArticle|ScholarlyArticle)"/i', $rawHtml)) {
        $articleScore += 40;
        $signals[] = 'Article Schema (+40 article)';
    }

    // WebPage schema with dateModified suggests article/blog (+15)
    if (preg_match('/"@type"\s*:\s*"WebPage"/i', $rawHtml) &&
        preg_match('/"dateModified"/i', $rawHtml)) {
        $articleScore += 15;
        $signals[] = 'WebPage with dateModified (+15 article)';
    }

    // Word count signals - articles have substantial text
    if ($wordCount >= 500) {
        $articleScore += 15;
        $signals[] = 'Word count 500+ (+15 article)';
    }
    if ($wordCount >= 1000) {
        $articleScore += 15;
        $signals[] = 'Word count 1000+ (+15 article)';
    }
    if ($wordCount >= 2000) {
        $articleScore += 10;
        $signals[] = 'Word count 2000+ (+10 article)';
    }

    // Author byline suggests article (+15)
    if ($hasAuthor) {
        $articleScore += 15;
        $signals[] = 'Has Author (+15 article)';
    }

    // Heading structure (multiple H2/H3) suggests article (+10)
    $h2Count = $xpath->query('//h2')->length;
    $h3Count = $xpath->query('//h3')->length;
    if ($h2Count >= 3 || $h3Count >= 5) {
        $articleScore += 10;
        $signals[] = 'Multiple headings (+10 article)';
    }

    // Article URL patterns (+10)
    $articleUrlPatterns = ['/blog/', '/article/', '/post/', '/news/', '/story/', '/guide/', '/how-to/', '/top-', '/best-'];
    foreach ($articleUrlPatterns as $pattern) {
        if (stripos($url, $pattern) !== false) {
            $articleScore += 10;
            $signals[] = 'Article URL pattern (+10 article)';
            break;
        }
    }

    // og:type article (+15)
    $ogType = $xpath->query('//meta[@property="og:type"]/@content');
    if ($ogType->length > 0) {
        $ogValue = strtolower($ogType->item(0)->nodeValue);
        if ($ogValue === 'article' || strpos($ogValue, 'article') !== false) {
            $articleScore += 15;
            $signals[] = 'OG:Article (+15 article)';
        }
    }

    // === E-COMMERCE PLATFORM DETECTION (+30 product) ===
    $ecommercePlatforms = [
        'shopify' => '/cdn\.shopify\.com|shopify\.com|Shopify\.|ShopifyBuy/i',
        'woocommerce' => '/woocommerce|wc-|wp-content.*woocommerce/i',
        'magento' => '/magento|mage/i',
        'bigcommerce' => '/bigcommerce\.com|data-bc-|bc-sf-/i',
        'squarespace' => '/squarespace.*commerce|sqsp.*product/i',
        'salesforce' => '/demandware\.static|sfcc\-/i',
        'prestashop' => '/prestashop/i',
        'opencart' => '/opencart/i',
        'volusion' => '/volusion/i',
        'ecwid' => '/ecwid/i',
        '3dcart' => '/3dcartstores/i',
        'netsuite' => '/netsuite/i',
    ];
    foreach ($ecommercePlatforms as $platform => $pattern) {
        if (preg_match($pattern, $rawHtml)) {
            $productScore += 30;
            $signals[] = 'E-commerce Platform (' . ucfirst($platform) . ') (+30 product)';
            break;
        }
    }

    // === PRIMARY PRODUCT SIGNALS ===

    // Product Schema JSON-LD (+40)
    if (preg_match('/"@type"\s*:\s*"Product"/i', $rawHtml) ||
        preg_match('/"@type"\s*:\s*\[\s*"Product"/i', $rawHtml)) {
        $productScore += 40;
        $signals[] = 'Product Schema (+40 product)';
    }

    // Open Graph product type (+20)
    if ($ogType->length > 0) {
        $ogValue = strtolower($ogType->item(0)->nodeValue);
        if (strpos($ogValue, 'product') !== false) {
            $productScore += 20;
            $signals[] = 'OG:Product (+20 product)';
        }
    }

    // Price element detection (+25) - but only for product-style pricing, not affiliate links
    $hasPriceElement = false;
    // Schema.org price with offers (indicates actual product for sale)
    if (preg_match('/"@type"\s*:\s*"Offer"/i', $rawHtml) &&
        preg_match('/"price"\s*:\s*["\d]/i', $rawHtml)) {
        $hasPriceElement = true;
    }
    // Itemprop price (actual product pricing)
    $priceItemprop = $xpath->query('//*[@itemprop="price"]');
    if ($priceItemprop->length > 0) {
        $hasPriceElement = true;
    }
    // Product-specific price classes (not generic "price" which could be in article text)
    $productPricePatterns = [
        '//*[contains(@class, "product-price")]',
        '//*[contains(@class, "productPrice")]',
        '//*[contains(@class, "sale-price")]',
        '//*[contains(@class, "current-price")]',
        '//*[@data-product-price]',
    ];
    foreach ($productPricePatterns as $pricePattern) {
        $priceElements = $xpath->query($pricePattern);
        if ($priceElements->length > 0) {
            $hasPriceElement = true;
            break;
        }
    }
    if ($hasPriceElement) {
        $productScore += 25;
        $signals[] = 'Price Element (+25 product)';
    }

    // Add to Cart / Buy Now button (+20)
    $cartPatterns = [
        '//button[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "add to cart")]',
        '//button[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "add to bag")]',
        '//button[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "buy now")]',
        '//a[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "add to cart")]',
        '//*[contains(@class, "add-to-cart") or contains(@class, "addtocart") or contains(@class, "add_to_cart")]',
        '//*[contains(@class, "AddToCart") or contains(@class, "addToCart")]',
        '//*[contains(@class, "buy-now") or contains(@class, "buynow")]',
        '//*[@data-action="add-to-cart"]',
        '//form[contains(@action, "cart")]//button[@type="submit"]',
    ];
    $hasCartButton = false;
    foreach ($cartPatterns as $pattern) {
        $nodes = $xpath->query($pattern);
        if ($nodes->length > 0) {
            $hasCartButton = true;
            break;
        }
    }
    if ($hasCartButton) {
        $productScore += 20;
        $signals[] = 'Add to Cart Button (+20 product)';
    }

    // === SECONDARY PRODUCT SIGNALS ===

    // Product URL patterns (+15)
    $productUrlPatterns = [
        '/product/', '/products/', '/item/', '/items/', '/dp/',
        '/gp/product/', '/shop/', '/buy/',
    ];
    foreach ($productUrlPatterns as $pattern) {
        if (stripos($url, $pattern) !== false) {
            $productScore += 15;
            $signals[] = 'Product URL Pattern (+15 product)';
            break;
        }
    }

    // SKU/Product ID (+10)
    $skuElements = $xpath->query('//*[@itemprop="sku"] | //*[@data-product-id] | //*[@data-sku]');
    if ($skuElements->length > 0 || preg_match('/"sku"\s*:\s*"/i', $rawHtml)) {
        $productScore += 10;
        $signals[] = 'SKU/Product ID (+10 product)';
    }

    // Quantity selector (+10)
    $quantityElements = $xpath->query('//input[@name="quantity" or @id="quantity"] | //select[contains(@name, "quantity")]');
    if ($quantityElements->length > 0) {
        $productScore += 10;
        $signals[] = 'Quantity Selector (+10 product)';
    }

    // Variant selectors (size, color) (+10)
    $variantElements = $xpath->query('//select[contains(@name, "size") or contains(@name, "color") or contains(@name, "variant")] | //*[contains(@class, "variant-selector") or contains(@class, "swatch")]');
    if ($variantElements->length > 0) {
        $productScore += 10;
        $signals[] = 'Variant Selectors (+10 product)';
    }

    // Product gallery (+10)
    $galleryElements = $xpath->query('//*[contains(@class, "product-gallery") or contains(@class, "product-images") or contains(@class, "product-thumbnails")]');
    if ($galleryElements->length > 0) {
        $productScore += 10;
        $signals[] = 'Product Gallery (+10 product)';
    }

    // === CALCULATE FINAL RESULT ===

    // Determine winner based on which score is higher
    $totalScore = $articleScore + $productScore;

    if ($productScore > $articleScore) {
        // Product page
        $pageType = 'product';
        $maxPossible = 175; // Rough max for product signals
        $confidence = min(95, round(($productScore / $maxPossible) * 100));
    } else {
        // Article page
        $pageType = 'article';
        $maxPossible = 130; // Rough max for article signals
        $confidence = min(95, round(($articleScore / $maxPossible) * 100));
    }

    // Boost confidence if the difference is large
    $difference = abs($articleScore - $productScore);
    if ($difference > 30) {
        $confidence = min(95, $confidence + 10);
    }

    // Minimum confidence of 50% if we have any signals for the winning type
    $winningScore = ($pageType === 'article') ? $articleScore : $productScore;
    if ($winningScore > 0 && $confidence < 50) {
        $confidence = 50;
    }

    return [
        'pageType' => $pageType,
        'confidence' => $confidence,
        'signals' => $signals,
        'articleScore' => $articleScore,
        'productScore' => $productScore
    ];
}

/**
 * Detect shipping information on product pages
 */
function detectShippingInfo($dom, $xpath, $rawHtml) {
    $result = [
        'hasShippingCost' => false,
        'hasFreeShipping' => false,
        'hasDeliveryEstimate' => false,
        'hasShippingPolicy' => false,
        'deliveryTimeText' => null
    ];

    $pageText = strtolower($dom->textContent ?? '');

    // Free shipping detection
    $freeShippingPatterns = [
        'free shipping',
        'free delivery',
        'free standard shipping',
        'ships free',
        'complimentary shipping'
    ];
    foreach ($freeShippingPatterns as $pattern) {
        if (strpos($pageText, $pattern) !== false) {
            $result['hasFreeShipping'] = true;
            $result['hasShippingCost'] = true; // Free is a type of cost info
            break;
        }
    }

    // Shipping cost displayed (look for shipping + price pattern)
    if (!$result['hasFreeShipping']) {
        $shippingElements = $xpath->query('//*[contains(@class, "shipping")] | //*[contains(@id, "shipping")]');
        foreach ($shippingElements as $el) {
            $text = $el->textContent;
            if (preg_match('/\$[\d.]+|£[\d.]+|€[\d.]+/', $text)) {
                $result['hasShippingCost'] = true;
                break;
            }
        }
        // Also check for shipping mentions with prices
        if (preg_match('/shipping[:\s]*\$[\d.]+|delivery[:\s]*\$[\d.]+/i', $pageText)) {
            $result['hasShippingCost'] = true;
        }
    }

    // Delivery estimate detection
    $deliveryPatterns = [
        '/(?:ships?|shipping|deliver(?:y|ed)?|arrives?|arrival|get it)(?:\s+(?:in|by|within))?\s*(?:\d+[-–]\d+\s*(?:business\s*)?days?|\d+\s*(?:business\s*)?days?|tomorrow|today|(?:mon|tue|wed|thu|fri|sat|sun)[a-z]*\s*,?\s*(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\s*\d+)/i',
        '/estimated\s*delivery/i',
        '/delivery\s*(?:date|time|estimate)/i',
        '/(?:order\s+(?:by|before|within))/i'
    ];
    foreach ($deliveryPatterns as $pattern) {
        if (preg_match($pattern, $pageText, $matches)) {
            $result['hasDeliveryEstimate'] = true;
            $result['deliveryTimeText'] = isset($matches[0]) ? trim($matches[0]) : null;
            break;
        }
    }

    // Shipping policy link
    $policyLinks = $xpath->query('//a[contains(translate(@href, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "shipping")]');
    if ($policyLinks->length > 0) {
        $result['hasShippingPolicy'] = true;
    }
    // Also check for shipping policy text links
    if (preg_match('/<a[^>]*>[^<]*shipping\s*(?:policy|info|information|details)[^<]*<\/a>/i', $rawHtml)) {
        $result['hasShippingPolicy'] = true;
    }

    return $result;
}

/**
 * Detect payment methods accepted
 */
function detectPaymentMethods($dom, $xpath, $rawHtml) {
    $result = [
        'hasPaymentMethods' => false,
        'methodsCount' => 0,
        'hasBuyNowPayLater' => false,
        'methods' => []
    ];

    $pageText = strtolower($dom->textContent ?? '');
    $rawHtmlLower = strtolower($rawHtml);

    // Payment method patterns to detect
    $paymentMethods = [
        'visa' => ['visa', 'visa.svg', 'visa.png', 'cc-visa'],
        'mastercard' => ['mastercard', 'master card', 'mastercard.svg', 'mastercard.png', 'cc-mastercard'],
        'amex' => ['american express', 'amex', 'amex.svg', 'amex.png', 'cc-amex'],
        'discover' => ['discover', 'discover.svg', 'discover.png', 'cc-discover'],
        'paypal' => ['paypal', 'paypal.svg', 'paypal.png'],
        'apple pay' => ['apple pay', 'applepay', 'apple-pay'],
        'google pay' => ['google pay', 'googlepay', 'google-pay', 'gpay'],
        'shop pay' => ['shop pay', 'shoppay'],
        'venmo' => ['venmo'],
        'stripe' => ['stripe', 'powered by stripe']
    ];

    // Buy now pay later services
    $bnplServices = [
        'klarna' => ['klarna'],
        'affirm' => ['affirm'],
        'afterpay' => ['afterpay', 'after pay'],
        'clearpay' => ['clearpay'],
        'sezzle' => ['sezzle'],
        'zip' => ['zip pay', 'quadpay']
    ];

    // Check for payment methods
    foreach ($paymentMethods as $name => $patterns) {
        foreach ($patterns as $pattern) {
            if (strpos($rawHtmlLower, $pattern) !== false) {
                $result['methods'][] = ucwords($name);
                break;
            }
        }
    }

    // Check for BNPL services
    foreach ($bnplServices as $name => $patterns) {
        foreach ($patterns as $pattern) {
            if (strpos($rawHtmlLower, $pattern) !== false) {
                $result['methods'][] = ucwords($name);
                $result['hasBuyNowPayLater'] = true;
                break;
            }
        }
    }

    // Also check for payment method containers
    $paymentContainers = $xpath->query('//*[contains(@class, "payment-method") or contains(@class, "payment-icon") or contains(@class, "accepted-payment") or contains(@class, "payment-options") or contains(@class, "cc-icons")]');
    if ($paymentContainers->length > 0) {
        $result['hasPaymentMethods'] = true;
    }

    // Check for "we accept" text pattern
    if (preg_match('/we\s*accept|payment\s*methods?|pay\s*with/i', $pageText)) {
        $result['hasPaymentMethods'] = true;
    }

    $result['methodsCount'] = count($result['methods']);
    if ($result['methodsCount'] > 0) {
        $result['hasPaymentMethods'] = true;
    }

    // Remove duplicates
    $result['methods'] = array_unique($result['methods']);
    $result['methodsCount'] = count($result['methods']);

    return $result;
}

/**
 * Detect warranty and guarantee information
 */
function detectWarrantyInfo($dom, $xpath, $rawHtml) {
    $result = [
        'hasWarranty' => false,
        'hasGuarantee' => false,
        'warrantyText' => null
    ];

    $pageText = strtolower($dom->textContent ?? '');

    // Warranty patterns
    $warrantyPatterns = [
        '/(\d+)[\s-]*(year|month|day)s?\s*warranty/i',
        '/warranty[:\s]+(\d+)\s*(year|month|day)s?/i',
        '/limited\s*warranty/i',
        '/manufacturer\s*warranty/i',
        '/lifetime\s*warranty/i',
        '/extended\s*warranty/i',
        '/product\s*warranty/i'
    ];

    foreach ($warrantyPatterns as $pattern) {
        if (preg_match($pattern, $pageText, $matches)) {
            $result['hasWarranty'] = true;
            $result['warrantyText'] = trim($matches[0]);
            break;
        }
    }

    // Also check schema for warranty
    if (preg_match('/"warranty"/i', $rawHtml)) {
        $result['hasWarranty'] = true;
    }

    // Guarantee patterns
    $guaranteePatterns = [
        '/money[\s-]*back\s*guarantee/i',
        '/satisfaction\s*guarante/i',
        '/(\d+)[\s-]*(day|month)\s*guarantee/i',
        '/100%\s*guarantee/i',
        '/full\s*refund\s*guarantee/i',
        '/risk[\s-]*free/i'
    ];

    foreach ($guaranteePatterns as $pattern) {
        if (preg_match($pattern, $pageText, $matches)) {
            $result['hasGuarantee'] = true;
            if (!$result['warrantyText']) {
                $result['warrantyText'] = trim($matches[0]);
            }
            break;
        }
    }

    return $result;
}

/**
 * Detect return and refund policy
 */
function detectReturnPolicy($dom, $xpath, $rawHtml) {
    $result = [
        'hasReturnPolicy' => false,
        'hasFreeReturns' => false,
        'returnPeriod' => null
    ];

    $pageText = strtolower($dom->textContent ?? '');

    // Return period detection
    $returnPatterns = [
        '/(\d+)[\s-]*day\s*return/i',
        '/return\s*(?:policy|period)[:\s]*(\d+)\s*days?/i',
        '/returns?\s*(?:within|accepted)\s*(\d+)\s*days?/i',
        '/(\d+)[\s-]*day\s*(?:money[\s-]*back|refund)/i'
    ];

    foreach ($returnPatterns as $pattern) {
        if (preg_match($pattern, $pageText, $matches)) {
            $result['hasReturnPolicy'] = true;
            $result['returnPeriod'] = isset($matches[1]) ? $matches[1] . ' days' : null;
            break;
        }
    }

    // Free returns detection
    $freeReturnPatterns = [
        'free returns',
        'free return',
        'easy returns',
        'hassle-free returns',
        'no-cost returns'
    ];
    foreach ($freeReturnPatterns as $pattern) {
        if (strpos($pageText, $pattern) !== false) {
            $result['hasFreeReturns'] = true;
            $result['hasReturnPolicy'] = true;
            break;
        }
    }

    // Return policy link
    $returnLinks = $xpath->query('//a[contains(translate(@href, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "return")] | //a[contains(translate(@href, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "refund")]');
    if ($returnLinks->length > 0) {
        $result['hasReturnPolicy'] = true;
    }

    // Schema merchant return policy
    if (preg_match('/"hasMerchantReturnPolicy"|"returnPolicy"/i', $rawHtml)) {
        $result['hasReturnPolicy'] = true;
    }

    return $result;
}

/**
 * Detect product specifications
 */
function detectProductSpecs($dom, $xpath, $rawHtml) {
    $result = [
        'hasSpecifications' => false,
        'specCount' => 0,
        'hasWeight' => false,
        'hasDimensions' => false,
        'hasMaterials' => false
    ];

    $pageText = strtolower($dom->textContent ?? '');

    // Look for specification tables or sections
    $specPatterns = [
        '//*[contains(@class, "specification") or contains(@class, "specs") or contains(@class, "tech-specs") or contains(@class, "product-details")]',
        '//*[contains(@id, "specification") or contains(@id, "specs") or contains(@id, "tech-specs")]',
        '//table[contains(@class, "spec") or contains(@class, "detail")]',
        '//h2[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "specification")] | //h3[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "specification")]'
    ];

    foreach ($specPatterns as $pattern) {
        $nodes = $xpath->query($pattern);
        if ($nodes->length > 0) {
            $result['hasSpecifications'] = true;
            // Try to count spec items (look for dt/dd pairs or table rows)
            foreach ($nodes as $node) {
                $specItems = $xpath->query('.//tr | .//dt | .//li', $node);
                $result['specCount'] += $specItems->length;
            }
            break;
        }
    }

    // Schema additionalProperty
    if (preg_match('/"additionalProperty"/i', $rawHtml)) {
        $result['hasSpecifications'] = true;
    }

    // Weight detection
    $weightPatterns = [
        '/weight[:\s]+[\d.]+\s*(?:kg|g|lb|lbs|oz|pound|ounce)/i',
        '/@itemprop\s*=\s*["\']weight["\']/i',
        '/product\s*weight/i'
    ];
    foreach ($weightPatterns as $pattern) {
        if (preg_match($pattern, $pageText) || preg_match($pattern, $rawHtml)) {
            $result['hasWeight'] = true;
            $result['specCount']++;
            break;
        }
    }

    // Dimensions detection
    $dimensionPatterns = [
        '/dimensions?[:\s]+[\d.]+\s*[x×]\s*[\d.]+/i',
        '/(?:length|width|height|depth)[:\s]+[\d.]+\s*(?:cm|mm|in|inch|"|ft|m)/i',
        '/@itemprop\s*=\s*["\'](?:width|height|depth)["\']/i',
        '/\d+["\']?\s*[x×]\s*\d+["\']?\s*[x×]\s*\d+/i'
    ];
    foreach ($dimensionPatterns as $pattern) {
        if (preg_match($pattern, $pageText) || preg_match($pattern, $rawHtml)) {
            $result['hasDimensions'] = true;
            $result['specCount']++;
            break;
        }
    }

    // Materials detection
    $materialPatterns = [
        '/material[:\s]+[a-zA-Z]/i',
        '/made\s*(?:of|from|with)\s+[a-zA-Z]+/i',
        '/(?:100%|genuine|real|synthetic|organic)\s+[a-zA-Z]+/i',
        '/@itemprop\s*=\s*["\']material["\']/i'
    ];
    foreach ($materialPatterns as $pattern) {
        if (preg_match($pattern, $pageText) || preg_match($pattern, $rawHtml)) {
            $result['hasMaterials'] = true;
            $result['specCount']++;
            break;
        }
    }

    // If no spec section found but we have individual specs
    if (!$result['hasSpecifications'] && ($result['hasWeight'] || $result['hasDimensions'] || $result['hasMaterials'])) {
        $result['hasSpecifications'] = true;
    }

    return $result;
}

/**
 * Detect product reviews and ratings
 */
function detectProductReviews($dom, $xpath, $rawHtml) {
    $result = [
        'hasReviews' => false,
        'hasRating' => false,
        'ratingValue' => null,
        'reviewCount' => null,
        'hasVerifiedReviews' => false
    ];

    $pageText = strtolower($dom->textContent ?? '');

    // Schema aggregateRating
    if (preg_match('/"aggregateRating"/i', $rawHtml)) {
        $result['hasRating'] = true;
        $result['hasReviews'] = true;

        // Try to extract rating value
        if (preg_match('/"ratingValue"\s*:\s*["\']?([\d.]+)/i', $rawHtml, $matches)) {
            $result['ratingValue'] = floatval($matches[1]);
        }
        // Try to extract review count
        if (preg_match('/"reviewCount"\s*:\s*["\']?(\d+)/i', $rawHtml, $matches)) {
            $result['reviewCount'] = intval($matches[1]);
        }
    }

    // Itemprop rating
    $ratingElements = $xpath->query('//*[@itemprop="ratingValue"]');
    if ($ratingElements->length > 0) {
        $result['hasRating'] = true;
        $ratingText = trim($ratingElements->item(0)->textContent);
        if (is_numeric($ratingText)) {
            $result['ratingValue'] = floatval($ratingText);
        }
    }

    // Itemprop review count
    $reviewCountElements = $xpath->query('//*[@itemprop="reviewCount"]');
    if ($reviewCountElements->length > 0) {
        $result['hasReviews'] = true;
        $countText = trim($reviewCountElements->item(0)->textContent);
        if (is_numeric($countText)) {
            $result['reviewCount'] = intval($countText);
        }
    }

    // Common review patterns
    $reviewPatterns = [
        '//*[contains(@class, "review") and not(contains(@class, "review-link"))]',
        '//*[contains(@class, "rating")]',
        '//*[contains(@class, "stars")]',
        '//*[contains(@id, "review")]'
    ];
    foreach ($reviewPatterns as $pattern) {
        $nodes = $xpath->query($pattern);
        if ($nodes->length > 0) {
            $result['hasReviews'] = true;
            break;
        }
    }

    // Review count text patterns
    if (preg_match('/(\d+)\s*(?:review|rating|customer)/i', $pageText, $matches)) {
        $result['hasReviews'] = true;
        if (!$result['reviewCount'] && intval($matches[1]) > 0) {
            $result['reviewCount'] = intval($matches[1]);
        }
    }

    // Star rating text patterns (e.g., "4.5 out of 5 stars")
    if (!$result['ratingValue'] && preg_match('/([\d.]+)\s*(?:out of|\/)\s*5\s*(?:star)?/i', $pageText, $matches)) {
        $result['hasRating'] = true;
        $result['ratingValue'] = floatval($matches[1]);
    }

    // Verified reviews detection
    $verifiedPatterns = [
        'verified purchase',
        'verified buyer',
        'verified review',
        'verified customer'
    ];
    foreach ($verifiedPatterns as $pattern) {
        if (strpos($pageText, $pattern) !== false) {
            $result['hasVerifiedReviews'] = true;
            $result['hasReviews'] = true;
            break;
        }
    }

    return $result;
}

/**
 * Detect price information on product pages
 */
function detectPriceInfo($dom, $xpath, $rawHtml) {
    $result = [
        'hasPrice' => false,
        'hasSalePrice' => false,
        'priceValue' => null,
        'currency' => null
    ];

    // Schema.org price
    if (preg_match('/"price"\s*:\s*["\']?([\d,.]+)/i', $rawHtml, $matches)) {
        $result['hasPrice'] = true;
        $result['priceValue'] = $matches[1];
    }

    // Currency from schema
    if (preg_match('/"priceCurrency"\s*:\s*["\']([\w]+)/i', $rawHtml, $matches)) {
        $result['currency'] = $matches[1];
    }

    // Itemprop price
    $priceElements = $xpath->query('//*[@itemprop="price"]');
    if ($priceElements->length > 0) {
        $result['hasPrice'] = true;
        $priceText = trim($priceElements->item(0)->textContent);
        if (!$result['priceValue'] && preg_match('/[\d,.]+/', $priceText, $matches)) {
            $result['priceValue'] = $matches[0];
        }
    }

    // Common price class patterns
    $priceClasses = $xpath->query('//*[contains(@class, "price") or contains(@class, "product-price") or contains(@class, "current-price")]');
    foreach ($priceClasses as $el) {
        $text = trim($el->textContent);
        if (preg_match('/[$£€¥₹]\s*([\d,.]+)|([\d,.]+)\s*[$£€¥₹]/', $text, $matches)) {
            $result['hasPrice'] = true;
            if (!$result['priceValue']) {
                $result['priceValue'] = isset($matches[1]) && $matches[1] ? $matches[1] : $matches[2];
            }
            // Detect currency
            if (!$result['currency']) {
                if (strpos($text, '$') !== false) $result['currency'] = 'USD';
                elseif (strpos($text, '£') !== false) $result['currency'] = 'GBP';
                elseif (strpos($text, '€') !== false) $result['currency'] = 'EUR';
                elseif (strpos($text, '¥') !== false) $result['currency'] = 'JPY';
                elseif (strpos($text, '₹') !== false) $result['currency'] = 'INR';
            }
            break;
        }
    }

    // Sale price detection
    $salePatterns = [
        '//*[contains(@class, "sale") or contains(@class, "discount") or contains(@class, "reduced")]',
        '//*[contains(@class, "was-price") or contains(@class, "original-price") or contains(@class, "compare-price")]'
    ];
    foreach ($salePatterns as $pattern) {
        $nodes = $xpath->query($pattern);
        if ($nodes->length > 0) {
            $result['hasSalePrice'] = true;
            break;
        }
    }

    // Text patterns for sale
    $pageText = strtolower($dom->textContent ?? '');
    if (preg_match('/save\s*\$?\d+|was\s*\$[\d.]+|(?:now|sale)\s*\$[\d.]+|\d+%\s*off/i', $pageText)) {
        $result['hasSalePrice'] = true;
    }

    return $result;
}

/**
 * Detect WHOIS information for domain trust signals
 * Checks if WHOIS is public/private and registration expiry
 */
function detectWhoisInfo($url) {
    $result = [
        'isPublic' => false,
        'isPrivate' => true, // Assume private by default
        'registrationYearsRemaining' => 0,
        'expiryDate' => null,
        'registrar' => null,
        'creationDate' => null,
        'domainAge' => null,
        'error' => null
    ];

    // Extract domain from URL
    $parsedUrl = parse_url($url);
    $host = $parsedUrl['host'] ?? '';

    // Remove www prefix
    $host = preg_replace('/^www\./i', '', $host);

    if (empty($host)) {
        $result['error'] = 'Could not parse domain from URL';
        return $result;
    }

    // Get the registrable domain (e.g., example.com from sub.example.com)
    $parts = explode('.', $host);
    if (count($parts) >= 2) {
        // Handle common TLDs - for most cases, take last 2 parts
        // For co.uk, com.au style TLDs, we'd need a more complex solution
        $domain = implode('.', array_slice($parts, -2));
    } else {
        $domain = $host;
    }

    // Try to get WHOIS data using shell command
    $whoisData = null;

    // Check if we're on Windows or Unix
    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
        // On Windows, try using whois if available or fall back to API
        $whoisData = @shell_exec("whois $domain 2>&1");
        if (empty($whoisData) || stripos($whoisData, 'not recognized') !== false) {
            // Fall back to a free WHOIS API
            $whoisData = fetchWhoisFromApi($domain);
        }
    } else {
        // Unix-based system
        $whoisData = @shell_exec("whois $domain 2>&1");
    }

    if (empty($whoisData)) {
        // Try API fallback
        $whoisData = fetchWhoisFromApi($domain);
    }

    if (empty($whoisData)) {
        $result['error'] = 'Could not retrieve WHOIS data';
        return $result;
    }

    // Parse WHOIS data
    $whoisLower = strtolower($whoisData);

    // Check for privacy protection indicators
    $privacyIndicators = [
        'privacy', 'private', 'redacted', 'data protected', 'withheld',
        'whoisguard', 'domains by proxy', 'contactprivacy', 'privacyprotect',
        'whois privacy', 'domain privacy', 'perfect privacy', 'id protect',
        'identity protect', 'contact privacy', 'registrant organization: privacy',
        'registrant name: privacy', 'registrant name: redacted',
        'registrant name: data protected', 'not disclosed',
        'statutory masking', 'gdpr masked', 'registration private'
    ];

    $hasPrivacyIndicator = false;
    foreach ($privacyIndicators as $indicator) {
        if (stripos($whoisData, $indicator) !== false) {
            $hasPrivacyIndicator = true;
            break;
        }
    }

    // Check for public registration indicators (real name/org visible)
    $publicIndicators = [
        'registrant name:', 'registrant organization:', 'registrant org:',
        'admin name:', 'admin organization:', 'tech name:'
    ];

    $hasRealInfo = false;
    foreach ($publicIndicators as $indicator) {
        if (preg_match('/' . preg_quote($indicator, '/') . '\s*([^\n]+)/i', $whoisData, $match)) {
            $value = trim($match[1]);
            // Check if it's actual information, not "REDACTED" or "Privacy" etc.
            if (!empty($value) &&
                stripos($value, 'privacy') === false &&
                stripos($value, 'redacted') === false &&
                stripos($value, 'protected') === false &&
                stripos($value, 'not disclosed') === false &&
                stripos($value, 'withheld') === false &&
                strlen($value) > 3) {
                $hasRealInfo = true;
                break;
            }
        }
    }

    // Determine if public or private
    if ($hasRealInfo && !$hasPrivacyIndicator) {
        $result['isPublic'] = true;
        $result['isPrivate'] = false;
    } else {
        $result['isPublic'] = false;
        $result['isPrivate'] = true;
    }

    // Extract expiry date
    $expiryPatterns = [
        '/(?:expir(?:y|ation|es)|registry expiry|registrar registration expiration)[^:]*:\s*([^\n]+)/i',
        '/(?:expir(?:y|ation) date|paid-till)[^:]*:\s*([^\n]+)/i',
        '/\[expires\s+on\]\s*([^\n]+)/i',
    ];

    foreach ($expiryPatterns as $pattern) {
        if (preg_match($pattern, $whoisData, $match)) {
            $dateStr = trim($match[1]);
            $expiryTimestamp = strtotime($dateStr);
            if ($expiryTimestamp && $expiryTimestamp > time()) {
                $result['expiryDate'] = date('Y-m-d', $expiryTimestamp);

                // Calculate years remaining
                $now = new DateTime();
                $expiry = new DateTime($result['expiryDate']);
                $diff = $now->diff($expiry);
                $yearsRemaining = $diff->y + ($diff->m / 12);
                $result['registrationYearsRemaining'] = round($yearsRemaining, 1);
            }
            break;
        }
    }

    // Extract creation date
    $creationPatterns = [
        '/(?:creation date|created|created on|registration date|registered)[^:]*:\s*([^\n]+)/i',
        '/\[created\s+on\]\s*([^\n]+)/i',
    ];

    foreach ($creationPatterns as $pattern) {
        if (preg_match($pattern, $whoisData, $match)) {
            $dateStr = trim($match[1]);
            $creationTimestamp = strtotime($dateStr);
            if ($creationTimestamp) {
                $result['creationDate'] = date('Y-m-d', $creationTimestamp);

                // Calculate domain age in years
                $now = new DateTime();
                $created = new DateTime($result['creationDate']);
                $diff = $created->diff($now);
                $result['domainAge'] = $diff->y + ($diff->m / 12);
                $result['domainAge'] = round($result['domainAge'], 1);
            }
            break;
        }
    }

    // Extract registrar
    if (preg_match('/registrar[^:]*:\s*([^\n]+)/i', $whoisData, $match)) {
        $result['registrar'] = trim($match[1]);
    }

    return $result;
}

/**
 * Fetch WHOIS data from a free API as fallback
 */
function fetchWhoisFromApi($domain) {
    // Try multiple free WHOIS APIs
    $apis = [
        "https://whois.freeaitools.org/?domain=$domain",
        // Add more fallback APIs if needed
    ];

    foreach ($apis as $apiUrl) {
        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'header' => 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'
            ]
        ]);

        $response = @file_get_contents($apiUrl, false, $context);
        if ($response) {
            // Try to decode if JSON
            $json = @json_decode($response, true);
            if ($json && isset($json['whois'])) {
                return $json['whois'];
            }
            return $response;
        }
    }

    return null;
}

function getScreenshot($url) {
    // Using a free screenshot API
    // You can replace this with other services like:
    // - screenshotapi.net
    // - apiflash.com
    // - screenshot.guru

    $encodedUrl = urlencode($url);

    // Using thumbnail.ws free tier (no API key needed for basic usage)
    // Alternatively, you could use: "https://api.apiflash.com/v1/urltoimage?access_key=YOUR_KEY&url=" . $encodedUrl

    // Using a free service that doesn't require API key
    $screenshotUrl = "https://image.thum.io/get/width/1200/crop/800/" . $url;

    return $screenshotUrl;
}
