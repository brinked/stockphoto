<?php
/**
 * Website Audit API
 * Main orchestrator for multi-page website audit workflow
 *
 * Endpoints:
 * - detect_types: Detect website types from homepage
 * - run_audit: Run full website audit with confirmed types
 * - discover_pages: Find required pages from homepage
 */

// Enable error reporting for debugging (remove in production)
error_reporting(E_ALL);
ini_set('display_errors', 0); // Don't display, but log them
ini_set('log_errors', 1);

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Include required files (provides fetchUrl and fetchUrlSafe functions)
require_once 'crawl.php';
require_once 'PageClassifier.php';

// Use fetchUrlSafe wrapper if available, otherwise wrap fetchUrl
if (!function_exists('fetchUrlSafe')) {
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
}

// Load settings
function loadAuditSettings() {
    $settingsFile = __DIR__ . '/settings.json';
    if (!file_exists($settingsFile)) {
        return null;
    }
    $content = file_get_contents($settingsFile);
    return json_decode($content, true);
}

/**
 * Detect website types from homepage content
 * Returns confidence scores for each type (0-1)
 */
function detectWebsiteTypes($dom, $xpath, $url, $rawHtml, $settings) {
    $types = [];
    $websiteTypes = $settings['website_types'] ?? [];

    // Extract schema types from the page
    $schemaTypes = extractSchemaTypes($rawHtml);

    // Get all links on the page
    $links = [];
    $linkNodes = $xpath->query('//a[@href]');
    foreach ($linkNodes as $node) {
        $href = strtolower($node->getAttribute('href'));
        $text = strtolower(trim($node->textContent));
        $links[] = ['href' => $href, 'text' => $text];
    }

    // Get page text content for keyword matching
    $bodyText = strtolower(getBodyTextContent($dom));

    foreach ($websiteTypes as $typeKey => $typeConfig) {
        if (!($typeConfig['enabled'] ?? true)) {
            continue;
        }

        $score = 0;
        $signals = $typeConfig['detection_signals'] ?? [];
        $maxScore = 100;

        // Check schema types (40 points max)
        $schemaTypesToCheck = $signals['schema_types'] ?? [];
        foreach ($schemaTypesToCheck as $schemaType) {
            if (in_array($schemaType, $schemaTypes)) {
                $score += 40;
                break; // Only count once
            }
        }

        // Check URL patterns in links (30 points max)
        $urlPatterns = $signals['url_patterns'] ?? [];
        $urlMatchCount = 0;
        foreach ($links as $link) {
            foreach ($urlPatterns as $pattern) {
                if (strpos($link['href'], $pattern) !== false) {
                    $urlMatchCount++;
                    break;
                }
            }
        }
        $score += min(30, $urlMatchCount * 10);

        // Check content keywords (30 points max)
        $keywords = $signals['content_keywords'] ?? [];
        $keywordMatchCount = 0;
        foreach ($keywords as $keyword) {
            if (stripos($bodyText, $keyword) !== false) {
                $keywordMatchCount++;
            }
        }
        $score += min(30, $keywordMatchCount * 5);

        // Calculate confidence (0-1)
        $confidence = min(1, $score / $maxScore);

        // Only include if confidence is above threshold (0.2 = 20%)
        if ($confidence >= 0.2) {
            $types[$typeKey] = [
                'confidence' => round($confidence, 2),
                'label' => $typeConfig['label'],
                'description' => $typeConfig['description'],
                'detected' => true
            ];
        }
    }

    // Sort by confidence descending
    uasort($types, function($a, $b) {
        return $b['confidence'] <=> $a['confidence'];
    });

    return $types;
}

/**
 * Extract schema.org types from page HTML
 */
function extractSchemaTypes($html) {
    $types = [];

    // Check JSON-LD
    if (preg_match_all('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches)) {
        foreach ($matches[1] as $jsonLd) {
            $data = json_decode($jsonLd, true);
            if ($data) {
                $extractedTypes = extractTypesFromJsonLd($data);
                $types = array_merge($types, $extractedTypes);
            }
        }
    }

    // Check microdata itemtype
    if (preg_match_all('/itemtype=["\']https?:\/\/schema\.org\/([^"\']+)["\']/', $html, $matches)) {
        $types = array_merge($types, $matches[1]);
    }

    return array_unique($types);
}

/**
 * Recursively extract @type from JSON-LD data
 */
function extractTypesFromJsonLd($data) {
    $types = [];

    if (is_array($data)) {
        if (isset($data['@type'])) {
            $type = $data['@type'];
            if (is_array($type)) {
                $types = array_merge($types, $type);
            } else {
                $types[] = $type;
            }
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $types = array_merge($types, extractTypesFromJsonLd($value));
            }
        }
    }

    return $types;
}

/**
 * Get text content from DOM body (audit-specific version)
 */
function getBodyTextContent($dom) {
    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body) {
        return '';
    }

    // Clone the body to avoid modifying the original
    $bodyClone = $body->cloneNode(true);

    // Create a temporary document for the clone
    $tempDoc = new DOMDocument();
    $tempDoc->appendChild($tempDoc->importNode($bodyClone, true));

    // Remove script and style elements from the clone
    $tempXpath = new DOMXPath($tempDoc);
    $scripts = $tempXpath->query('//script | //style | //noscript');
    foreach ($scripts as $script) {
        $script->parentNode->removeChild($script);
    }

    return $tempDoc->textContent;
}

/**
 * Discover required pages by scanning links on homepage
 */
function discoverRequiredPages($dom, $xpath, $baseUrl, $websiteTypes, $settings) {
    $discoveredPages = [];
    $parsedBase = parse_url($baseUrl);
    $baseDomain = $parsedBase['host'] ?? '';
    $baseScheme = $parsedBase['scheme'] ?? 'https';

    // Get all required page types for detected website types
    $requiredPageTypes = [];
    $requiredPages = $settings['required_pages'] ?? [];

    foreach ($websiteTypes as $typeKey => $typeData) {
        if (isset($requiredPages[$typeKey])) {
            foreach ($requiredPages[$typeKey] as $pageKey => $pageConfig) {
                if (!isset($requiredPageTypes[$pageKey])) {
                    $requiredPageTypes[$pageKey] = $pageConfig;
                }
            }
        }
    }

    // Get detection patterns
    $detectionPatterns = $settings['page_detection_patterns'] ?? [];

    // Scan all links on the page
    $linkNodes = $xpath->query('//a[@href]');

    foreach ($linkNodes as $node) {
        $href = $node->getAttribute('href');
        $linkText = strtolower(trim($node->textContent));

        // Skip empty, javascript, and anchor links
        if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
            continue;
        }

        // Resolve relative URLs
        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) {
            continue;
        }

        // Check if it's an internal link
        $parsedLink = parse_url($resolvedUrl);
        $linkDomain = $parsedLink['host'] ?? '';

        if ($linkDomain !== $baseDomain && !empty($linkDomain)) {
            continue; // Skip external links
        }

        $linkPath = $parsedLink['path'] ?? '';

        // Check each required page type
        foreach ($requiredPageTypes as $pageKey => $pageConfig) {
            // Skip if already found
            if (isset($discoveredPages[$pageKey])) {
                continue;
            }

            $patterns = $detectionPatterns[$pageKey] ?? [];
            $urlPatterns = $patterns['url_patterns'] ?? [];
            $textPatterns = $patterns['link_text_patterns'] ?? [];

            // Check URL patterns
            foreach ($urlPatterns as $pattern) {
                if (stripos($linkPath, $pattern) !== false) {
                    $discoveredPages[$pageKey] = [
                        'url' => $resolvedUrl,
                        'matched_by' => 'url_pattern',
                        'pattern' => $pattern,
                        'link_text' => $node->textContent,
                        'severity' => $pageConfig['severity'] ?? 'moderate',
                        'required' => $pageConfig['required'] ?? true
                    ];
                    break 2; // Found this page type, move to next
                }
            }

            // Check link text patterns
            foreach ($textPatterns as $pattern) {
                if (preg_match('/' . $pattern . '/i', $linkText)) {
                    $discoveredPages[$pageKey] = [
                        'url' => $resolvedUrl,
                        'matched_by' => 'link_text',
                        'pattern' => $pattern,
                        'link_text' => $node->textContent,
                        'severity' => $pageConfig['severity'] ?? 'moderate',
                        'required' => $pageConfig['required'] ?? true
                    ];
                    break 2; // Found this page type, move to next
                }
            }
        }
    }

    // Also check for common footer locations where these links appear
    $footerNodes = $xpath->query('//footer//a[@href] | //*[contains(@class, "footer")]//a[@href]');
    foreach ($footerNodes as $node) {
        $href = $node->getAttribute('href');
        $linkText = strtolower(trim($node->textContent));

        if (empty($href) || strpos($href, 'javascript:') === 0) {
            continue;
        }

        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) {
            continue;
        }

        $linkPath = parse_url($resolvedUrl, PHP_URL_PATH) ?? '';

        foreach ($requiredPageTypes as $pageKey => $pageConfig) {
            if (isset($discoveredPages[$pageKey])) {
                continue;
            }

            $patterns = $detectionPatterns[$pageKey] ?? [];
            $urlPatterns = $patterns['url_patterns'] ?? [];
            $textPatterns = $patterns['link_text_patterns'] ?? [];

            foreach ($urlPatterns as $pattern) {
                if (stripos($linkPath, $pattern) !== false) {
                    $discoveredPages[$pageKey] = [
                        'url' => $resolvedUrl,
                        'matched_by' => 'footer_url_pattern',
                        'pattern' => $pattern,
                        'link_text' => $node->textContent,
                        'severity' => $pageConfig['severity'] ?? 'moderate',
                        'required' => $pageConfig['required'] ?? true
                    ];
                    break 2;
                }
            }

            foreach ($textPatterns as $pattern) {
                if (preg_match('/' . $pattern . '/i', $linkText)) {
                    $discoveredPages[$pageKey] = [
                        'url' => $resolvedUrl,
                        'matched_by' => 'footer_link_text',
                        'pattern' => $pattern,
                        'link_text' => $node->textContent,
                        'severity' => $pageConfig['severity'] ?? 'moderate',
                        'required' => $pageConfig['required'] ?? true
                    ];
                    break 2;
                }
            }
        }
    }

    return $discoveredPages;
}

/**
 * Resolve relative URL to absolute
 */
function resolveUrl($baseUrl, $relativeUrl) {
    // If already absolute, return as-is
    if (preg_match('/^https?:\/\//i', $relativeUrl)) {
        return $relativeUrl;
    }

    $parsed = parse_url($baseUrl);
    $scheme = $parsed['scheme'] ?? 'https';
    $host = $parsed['host'] ?? '';

    if (empty($host)) {
        return null;
    }

    // Handle protocol-relative URLs
    if (strpos($relativeUrl, '//') === 0) {
        return $scheme . ':' . $relativeUrl;
    }

    // Handle root-relative URLs
    if (strpos($relativeUrl, '/') === 0) {
        return $scheme . '://' . $host . $relativeUrl;
    }

    // Handle relative URLs
    $basePath = $parsed['path'] ?? '/';
    $baseDir = dirname($basePath);

    return $scheme . '://' . $host . $baseDir . '/' . $relativeUrl;
}

/**
 * Detect homepage factors based on website type
 */
function detectHomepageFactors($dom, $xpath, $rawHtml, $websiteTypes, $settings) {
    $results = [];
    $homepageFactors = $settings['homepage_factors'] ?? [];

    foreach ($websiteTypes as $typeKey => $typeData) {
        $factorKey = $typeKey;
        $typeFactors = $homepageFactors[$factorKey] ?? [];

        if (empty($typeFactors)) {
            continue;
        }

        $results[$typeKey] = [
            'label' => $typeData['label'],
            'factors' => []
        ];

        foreach ($typeFactors as $factorName => $factorConfig) {
            $detection = $factorConfig['detection'] ?? [];
            $found = false;
            $value = null;
            $method = null;

            // Check CSS selectors
            $selectors = $detection['selectors'] ?? [];
            foreach ($selectors as $selector) {
                $elements = querySelectorAll($xpath, $selector);
                foreach ($elements as $element) {
                    // For image-related factors, check for img elements
                    if (in_array($factorName, ['featured_image', 'product_images', 'videos'])) {
                        if ($element->nodeName === 'img' || $element->nodeName === 'video' || $element->nodeName === 'iframe') {
                            $found = true;
                            $method = 'selector';
                            $value = 'Found';
                            break 2;
                        }
                        // For containers with images/videos inside
                        $imgNodes = $element->getElementsByTagName('img');
                        $videoNodes = $element->getElementsByTagName('video');
                        $iframeNodes = $element->getElementsByTagName('iframe');
                        if (($imgNodes && $imgNodes->length > 0) || ($videoNodes && $videoNodes->length > 0) || ($iframeNodes && $iframeNodes->length > 0)) {
                            $found = true;
                            $method = 'selector';
                            $value = 'Found';
                            break 2;
                        }
                        continue;
                    }

                    $candidateValue = trim($element->textContent);

                    // For date factors (publish_date, last_updated), validate the value looks like a date
                    if (in_array($factorName, ['publish_date', 'last_updated'])) {
                        // Check for time element with datetime attribute first
                        if ($element->nodeName === 'time' && $element->hasAttribute('datetime')) {
                            $found = true;
                            $method = 'selector';
                            $value = $element->getAttribute('datetime');
                            break 2;
                        }
                        // Value must contain a date pattern (month name or numeric date format)
                        if (!preg_match('/(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+\d{1,2}/i', $candidateValue) &&
                            !preg_match('/\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}/', $candidateValue) &&
                            !preg_match('/\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}/', $candidateValue)) {
                            continue; // Skip this element, try next one
                        }
                    }

                    $found = true;
                    $method = 'selector';
                    $value = $candidateValue;
                    if (strlen($value) > 100) {
                        $value = substr($value, 0, 100) . '...';
                    }
                    break 2;
                }
            }

            // Check regex patterns if not found
            if (!$found) {
                $patterns = $detection['patterns'] ?? [];
                foreach ($patterns as $pattern) {
                    if (preg_match('/' . $pattern . '/i', $rawHtml, $matches)) {
                        $found = true;
                        $method = 'pattern';
                        $value = $matches[0];
                        break;
                    }
                }
            }

            // Check keywords if not found
            if (!$found) {
                $keywords = $detection['keywords'] ?? [];
                foreach ($keywords as $keyword) {
                    if (stripos($rawHtml, $keyword) !== false) {
                        $found = true;
                        $method = 'keyword';
                        $value = $keyword;
                        break;
                    }
                }
            }

            $results[$typeKey]['factors'][$factorName] = [
                'label' => $factorConfig['label'],
                'severity' => $factorConfig['severity'],
                'weight' => $factorConfig['weight'],
                'found' => $found,
                'value' => $value,
                'method' => $method
            ];
        }
    }

    return $results;
}

/**
 * Simple CSS selector to XPath conversion
 */
function querySelectorAll($xpath, $selector) {
    $xpathQuery = cssToXpath($selector);
    try {
        $result = $xpath->query($xpathQuery);
        return $result ? iterator_to_array($result) : [];
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Convert CSS selector to XPath (simplified)
 */
function cssToXpath($selector) {
    $selector = trim($selector);

    // Handle ID selector
    if (preg_match('/^#([\w-]+)$/', $selector, $matches)) {
        return "//*[@id='{$matches[1]}']";
    }

    // Handle class selector
    if (preg_match('/^\.([\w-]+)$/', $selector, $matches)) {
        return "//*[contains(concat(' ', normalize-space(@class), ' '), ' {$matches[1]} ')]";
    }

    // Handle attribute contains selector [attr*='value']
    if (preg_match('/^(\w+)?\[(\w+)\*=[\'"]([^\'"]+)[\'"]\]$/', $selector, $matches)) {
        $tag = $matches[1] ?: '*';
        return "//{$tag}[contains(@{$matches[2]}, '{$matches[3]}')]";
    }

    // Handle attribute starts with selector [attr^='value']
    if (preg_match('/^(\w+)?\[(\w+)\^=[\'"]([^\'"]+)[\'"]\]$/', $selector, $matches)) {
        $tag = $matches[1] ?: '*';
        return "//{$tag}[starts-with(@{$matches[2]}, '{$matches[3]}')]";
    }

    // Handle element with class
    if (preg_match('/^(\w+)\.([\w-]+)$/', $selector, $matches)) {
        return "//{$matches[1]}[contains(concat(' ', normalize-space(@class), ' '), ' {$matches[2]} ')]";
    }

    // Handle element with attribute contains [class*='value']
    if (preg_match('/^\[class\*=[\'"]([^\'"]+)[\'"]\]$/', $selector, $matches)) {
        return "//*[contains(@class, '{$matches[1]}')]";
    }

    // Handle element with id*='value'
    if (preg_match('/^\[id\*=[\'"]([^\'"]+)[\'"]\]$/', $selector, $matches)) {
        return "//*[contains(@id, '{$matches[1]}')]";
    }

    // Handle itemtype contains
    if (preg_match('/^\[itemtype\*=[\'"]([^\'"]+)[\'"]\]$/', $selector, $matches)) {
        return "//*[contains(@itemtype, '{$matches[1]}')]";
    }

    // Handle simple element selector
    if (preg_match('/^[\w-]+$/', $selector)) {
        return "//{$selector}";
    }

    // Fallback: try to use it as element name
    return "//{$selector}";
}

/**
 * Analyze a discovered page for its specific factors
 * @param string $url - URL to analyze
 * @param string $pageType - Type of page (contact_us, product, etc.)
 * @param array $settings - Full settings array
 * @param string $websiteType - The website type context (local_business, ecommerce, etc.)
 */
function analyzeDiscoveredPage($url, $pageType, $settings, $websiteType = 'local_business', $prefetchedHtml = null) {
    // Use pre-fetched HTML if provided, otherwise fetch the page
    if ($prefetchedHtml !== null) {
        $html = $prefetchedHtml;
    } else {
        $fetchResult = fetchUrlSafe($url);

        if (!$fetchResult['success']) {
            return [
                'success' => false,
                'error' => $fetchResult['error'] ?? 'Failed to fetch page',
                'url' => $url,
                'pageType' => $pageType
            ];
        }

        $html = $fetchResult['html'];
    }

    // Parse HTML - use same approach as crawl.php for consistent detection
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    libxml_use_internal_errors(true);
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    // Determine which factor set to use based on page type and website type
    $factorKey = null;
    if ($pageType === 'contact_us') {
        if ($websiteType === 'ecommerce') {
            $factorKey = 'ecommerce_contact_page';
        } else {
            $factorKey = 'local_business_contact_page';
        }
    } elseif ($pageType === 'product') {
        $factorKey = 'ecommerce_product_page';
    } elseif ($pageType === 'article') {
        $factorKey = 'blog_content_article_page';
    }

    // If we have specific factors for this page type, analyze them
    if ($factorKey && isset($settings['homepage_factors'][$factorKey])) {
        $pageFactors = $settings['homepage_factors'][$factorKey];
        $factorResults = [];

        foreach ($pageFactors as $factorName => $factorConfig) {
            $detection = $factorConfig['detection'] ?? [];
            $found = false;
            $value = null;
            $method = null;

            // Check selectors
            foreach ($detection['selectors'] ?? [] as $selector) {
                $elements = querySelectorAll($xpath, $selector);
                foreach ($elements as $element) {
                    // For image-related factors, check for img elements
                    if (in_array($factorName, ['featured_image', 'product_images', 'videos'])) {
                        if ($element->nodeName === 'img' || $element->nodeName === 'video' || $element->nodeName === 'iframe') {
                            $found = true;
                            $method = 'selector';
                            $value = 'Found';
                            break 2;
                        }
                        // For containers with images/videos inside
                        $imgNodes = $element->getElementsByTagName('img');
                        $videoNodes = $element->getElementsByTagName('video');
                        $iframeNodes = $element->getElementsByTagName('iframe');
                        if (($imgNodes && $imgNodes->length > 0) || ($videoNodes && $videoNodes->length > 0) || ($iframeNodes && $iframeNodes->length > 0)) {
                            $found = true;
                            $method = 'selector';
                            $value = 'Found';
                            break 2;
                        }
                        continue;
                    }

                    $candidateValue = trim($element->textContent);

                    // For date factors (publish_date, last_updated), validate the value looks like a date
                    if (in_array($factorName, ['publish_date', 'last_updated'])) {
                        // Check for time element with datetime attribute first
                        if ($element->nodeName === 'time' && $element->hasAttribute('datetime')) {
                            $found = true;
                            $method = 'selector';
                            $value = $element->getAttribute('datetime');
                            break 2;
                        }
                        // Value must contain a date pattern (month name or numeric date format)
                        if (!preg_match('/(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+\d{1,2}/i', $candidateValue) &&
                            !preg_match('/\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}/', $candidateValue) &&
                            !preg_match('/\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}/', $candidateValue)) {
                            continue; // Skip this element, try next one
                        }
                    }

                    $found = true;
                    $method = 'selector';
                    $value = $candidateValue;
                    if (strlen($value) > 100) {
                        $value = substr($value, 0, 100) . '...';
                    }
                    break 2;
                }
            }

            // Check patterns
            if (!$found) {
                foreach ($detection['patterns'] ?? [] as $pattern) {
                    if (@preg_match('/' . $pattern . '/i', $html, $matches)) {
                        $found = true;
                        $method = 'pattern';
                        $value = $matches[0];
                        break;
                    }
                }
            }

            // Check keywords
            if (!$found) {
                foreach ($detection['keywords'] ?? [] as $keyword) {
                    if (stripos($html, $keyword) !== false) {
                        $found = true;
                        $method = 'keyword';
                        $value = $keyword;
                        break;
                    }
                }
            }

            $factorResults[$factorName] = [
                'label' => $factorConfig['label'],
                'severity' => $factorConfig['severity'],
                'weight' => $factorConfig['weight'],
                'found' => $found,
                'value' => $value,
                'method' => $method
            ];
        }

        $result = [
            'success' => true,
            'url' => $url,
            'pageType' => $pageType,
            'factorCategory' => $factorKey,
            'factors' => $factorResults
        ];

        // For product pages, validate and collect detailed metrics
        if ($pageType === 'product') {
            // Use PageClassifier for comprehensive validation
            $classification = classifyPage($html, $url);
            $result['isValidProductPage'] = ($classification['type'] === 'product') ||
                ($classification['scores']['product'] >= 50 &&
                 $classification['scores']['product'] > $classification['scores']['category'] + 20);
            $result['classification'] = $classification;

            // Collect detailed product metrics using crawl.php functions
            $result['productMetrics'] = [
                'shippingInfo' => detectShippingInfo($dom, $xpath, $html),
                'paymentMethods' => detectPaymentMethods($dom, $xpath, $html),
                'warrantyInfo' => detectWarrantyInfo($dom, $xpath, $html),
                'returnPolicy' => detectReturnPolicy($dom, $xpath, $html),
                'productSpecs' => detectProductSpecs($dom, $xpath, $html),
                'productReviews' => detectProductReviews($dom, $xpath, $html),
                'priceInfo' => detectPriceInfo($dom, $xpath, $html)
            ];
        }

        // For article pages, validate and collect detailed metrics
        if ($pageType === 'article') {
            // Use PageClassifier for comprehensive validation
            $classification = classifyPage($html, $url);
            $result['isValidArticlePage'] = ($classification['type'] === 'article') ||
                ($classification['scores']['article'] >= 50);
            $result['classification'] = $classification;

            // Collect detailed article metrics
            $content = extractMainContent($dom, $xpath);
            $words = str_word_count($content);

            // Get author details (function from crawl.php)
            $authorDetails = detectAuthorDetails($dom, $xpath);

            // Get date information
            $dateInfo = extractArticleDateInfo($dom, $xpath, $html);

            // Get content structure
            $h2 = $xpath->query('//h2');
            $h3 = $xpath->query('//h3');
            $lists = $xpath->query('//ul | //ol');
            $images = $xpath->query('//img');

            // Count substantial images
            $imageCount = 0;
            foreach ($images as $img) {
                $width = $img->getAttribute('width');
                $height = $img->getAttribute('height');
                if ((!$width || $width > 50) && (!$height || $height > 50)) {
                    $imageCount++;
                }
            }

            // Detect videos
            $videoCount = 0;
            $videoElements = $xpath->query('//video');
            $videoCount += $videoElements->length;
            $youtubeIframes = $xpath->query('//iframe[contains(@src, "youtube.com") or contains(@src, "youtu.be")]');
            $videoCount += $youtubeIframes->length;
            $vimeoIframes = $xpath->query('//iframe[contains(@src, "vimeo.com")]');
            $videoCount += $vimeoIframes->length;

            // Detect TOC
            $tocElements = $xpath->query('//*[contains(@class, "toc") or contains(@class, "table-of-contents") or contains(@id, "toc")]');
            $hasTOC = $tocElements->length > 0;

            // Detect FAQ
            $faqElements = $xpath->query('//*[contains(@class, "faq") or contains(@id, "faq")]');
            $hasFAQ = $faqElements->length > 0;
            if (!$hasFAQ && preg_match('/frequently\s*asked\s*questions|f\.?a\.?q\.?s?/i', $html)) {
                $hasFAQ = true;
            }

            // Get schema info (function from crawl.php)
            $schemaMarkup = detectSchemaMarkup($dom, $xpath, $html);

            // Calculate reading level (function from crawl.php)
            $readingLevel = calculateReadingLevel($content);

            $result['articleMetrics'] = [
                'wordCount' => $words,
                'readingTime' => ceil($words / 200),
                'readingLevel' => $readingLevel,
                'headingCount' => $h2->length + $h3->length,
                'h2Count' => $h2->length,
                'h3Count' => $h3->length,
                'listCount' => $lists->length,
                'imageCount' => $imageCount,
                'videoCount' => $videoCount,
                'hasTOC' => $hasTOC,
                'hasFAQ' => $hasFAQ,
                'authorDetails' => $authorDetails,
                'dateInfo' => $dateInfo,
                'schemaMarkup' => $schemaMarkup
            ];
        }

        return $result;
    }

    // For other pages, just verify they exist and have content
    $bodyText = getBodyTextContent($dom);
    $wordCount = str_word_count($bodyText);

    return [
        'success' => true,
        'url' => $url,
        'pageType' => $pageType,
        'wordCount' => $wordCount,
        'hasContent' => $wordCount > 50
    ];
}

/**
 * Discover article pages for blog/content sites
 * Uses scoring to prioritize the most likely article links
 */
function discoverArticlePages($dom, $xpath, $baseUrl, $limit = 3) {
    $candidatePages = [];
    $parsedBase = parse_url($baseUrl);
    $baseDomain = $parsedBase['host'] ?? '';

    // URL patterns that suggest article/blog content
    $articlePatterns = [
        '/blog/', '/article/', '/post/', '/news/', '/story/', '/entry/'
    ];

    // URL patterns that suggest category/listing pages (avoid these)
    $categoryPatterns = [
        '/category/', '/categories/', '/tag/', '/tags/', '/author/', '/authors/',
        '/page/', '/search/', '/archive/', '/archives/'
    ];

    // Skip patterns for non-article pages
    $skipPatterns = ['/about', '/contact', '/privacy', '/terms', '/login', '/register', '/cart', '/checkout', '/shop', '/product'];

    $linkNodes = $xpath->query('//a[@href]');
    $seenUrls = [];

    // Check all links and score them
    foreach ($linkNodes as $node) {
        if (count($candidatePages) >= ($limit * 3)) { // Get more candidates than needed
            break;
        }

        $href = $node->getAttribute('href');
        $linkText = trim($node->textContent);

        // Skip empty, javascript, and anchor links
        if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
            continue;
        }

        // Skip short link text (likely not article titles)
        if (strlen($linkText) < 15) {
            continue;
        }

        // Resolve relative URLs
        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) {
            continue;
        }

        // Check if it's an internal link
        $parsedLink = parse_url($resolvedUrl);
        $linkDomain = $parsedLink['host'] ?? '';

        if ($linkDomain !== $baseDomain && !empty($linkDomain)) {
            continue; // Skip external links
        }

        // Skip if already seen
        if (isset($seenUrls[$resolvedUrl])) {
            continue;
        }

        $linkPath = strtolower($parsedLink['path'] ?? '');

        // Skip obvious non-article pages
        $shouldSkip = false;
        foreach ($skipPatterns as $skip) {
            if (strpos($linkPath, $skip) !== false) {
                $shouldSkip = true;
                break;
            }
        }
        if ($shouldSkip) {
            continue;
        }

        // Skip category/listing pages
        $isCategory = false;
        foreach ($categoryPatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                $isCategory = true;
                break;
            }
        }
        if ($isCategory) {
            continue;
        }

        // Calculate score for this link
        $score = 0;
        $isArticle = false;

        // Check URL patterns
        foreach ($articlePatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                $score += 3;
                $isArticle = true;
                break;
            }
        }

        // Check if link is inside an article container
        $parent = $node->parentNode;
        $grandParent = $parent ? $parent->parentNode : null;

        // Check for Article/BlogPosting schema
        if ($parent) {
            $itemtype = $parent->getAttribute('itemtype') ?? '';
            if (stripos($itemtype, 'Article') !== false || stripos($itemtype, 'BlogPosting') !== false) {
                $score += 4;
                $isArticle = true;
            }
        }

        // Check parent class names for article indicators
        $checkElements = [$parent, $grandParent];
        foreach ($checkElements as $elem) {
            if ($elem) {
                $elemClass = $elem->getAttribute('class') ?? '';
                $elemTag = strtolower($elem->nodeName ?? '');

                if ($elemTag === 'article') {
                    $score += 3;
                    $isArticle = true;
                }

                if (preg_match('/\b(post|article|entry|blog-item|news-item)\b/i', $elemClass)) {
                    $score += 2;
                    $isArticle = true;
                }

                // Check for date elements nearby (suggests article listing)
                if (preg_match('/\b(date|time|posted|published)\b/i', $elemClass)) {
                    $score += 1;
                }
            }
        }

        // Check if link text looks like an article title (not "Read More", "View All", etc.)
        $lowerLinkText = strtolower($linkText);
        if (!preg_match('/^(read more|view all|see all|more|learn more|click here|continue|load more)/i', $lowerLinkText)) {
            // Title-like text (longer, not generic)
            if (strlen($linkText) > 20 && strlen($linkText) < 200) {
                $score += 1;
            }
        } else {
            $score -= 2; // Penalize generic link text
        }

        if ($isArticle && $score >= 2) {
            $seenUrls[$resolvedUrl] = true;
            $candidatePages[] = [
                'url' => $resolvedUrl,
                'title' => $linkText ?: 'Article Page',
                'path' => $parsedLink['path'] ?? '',
                'score' => $score
            ];
        }
    }

    // Sort by score and return top candidates
    usort($candidatePages, function($a, $b) {
        return $b['score'] - $a['score'];
    });

    return array_slice($candidatePages, 0, $limit);
}

/**
 * Extract candidate article links from a blog/listing page
 * Does NOT try to guess page types - just gathers links from article-like containers
 * PageClassifier will determine actual page type when each candidate is fetched
 */
function extractArticleCandidateLinks($dom, $xpath, $pageUrl, $limit = 12) {
    $candidates = [];
    $parsedBase = parse_url($pageUrl);
    $baseDomain = $parsedBase['host'] ?? '';
    $seenUrls = [];

    // URL patterns that suggest category/listing pages (avoid these)
    $categoryPatterns = [
        '/category/', '/categories/', '/tag/', '/tags/', '/author/', '/authors/',
        '/page/', '/search/', '/archive/', '/archives/', '/page-'
    ];

    // Skip patterns for non-article pages
    $skipPatterns = [
        '/about', '/contact', '/privacy', '/terms', '/login', '/register',
        '/cart', '/checkout', '/shop', '/product', '/account', '/wishlist'
    ];

    // Priority 1: Look for links inside <article> tags
    $articleLinks = $xpath->query('//article//a[@href]');
    foreach ($articleLinks as $node) {
        if (count($candidates) >= $limit) break;
        $candidate = extractArticleLinkCandidate($node, $pageUrl, $baseDomain, $seenUrls, $categoryPatterns, $skipPatterns);
        if ($candidate) {
            $candidate['source'] = 'article_tag';
            $candidates[] = $candidate;
            $seenUrls[$candidate['url']] = true;
        }
    }

    // Priority 2: Look for links inside blog/post containers
    $blogContainerSelectors = [
        '//*[contains(@class, "blog")]//a[@href]',
        '//*[contains(@class, "post")]//a[@href]',
        '//*[contains(@class, "entry")]//a[@href]',
        '//*[contains(@class, "news")]//a[@href]',
        '//*[contains(@class, "article")]//a[@href]',
        '//*[contains(@class, "story")]//a[@href]'
    ];

    foreach ($blogContainerSelectors as $selector) {
        if (count($candidates) >= $limit) break;
        $links = $xpath->query($selector);
        foreach ($links as $node) {
            if (count($candidates) >= $limit) break;
            $candidate = extractArticleLinkCandidate($node, $pageUrl, $baseDomain, $seenUrls, $categoryPatterns, $skipPatterns);
            if ($candidate) {
                $candidate['source'] = 'blog_container';
                $candidates[] = $candidate;
                $seenUrls[$candidate['url']] = true;
            }
        }
    }

    // Priority 3: Links with article-like URL patterns
    if (count($candidates) < $limit) {
        $allLinks = $xpath->query('//a[@href]');
        foreach ($allLinks as $node) {
            if (count($candidates) >= $limit) break;

            $href = $node->getAttribute('href');
            if (empty($href)) continue;

            $resolvedUrl = resolveUrl($pageUrl, $href);
            if (!$resolvedUrl || isset($seenUrls[$resolvedUrl])) continue;

            $linkPath = strtolower(parse_url($resolvedUrl, PHP_URL_PATH) ?? '');

            // Check if URL looks like an article
            $articlePatterns = ['/blog/', '/article/', '/post/', '/news/', '/story/'];
            $looksLikeArticle = false;
            foreach ($articlePatterns as $pattern) {
                if (strpos($linkPath, $pattern) !== false) {
                    $looksLikeArticle = true;
                    break;
                }
            }

            // Also check for long slugs with hyphens (article titles in URL)
            $lastSegment = basename($linkPath);
            $lastSegmentClean = preg_replace('/\.(html?|php|aspx?)$/i', '', $lastSegment);
            $hyphenCount = substr_count($lastSegmentClean, '-');
            if ($hyphenCount >= 4 && strlen($lastSegmentClean) > 30) {
                $looksLikeArticle = true;
            }

            if ($looksLikeArticle) {
                $candidate = extractArticleLinkCandidate($node, $pageUrl, $baseDomain, $seenUrls, $categoryPatterns, $skipPatterns);
                if ($candidate) {
                    $candidate['source'] = 'url_pattern';
                    $candidates[] = $candidate;
                    $seenUrls[$candidate['url']] = true;
                }
            }
        }
    }

    return $candidates;
}

/**
 * Helper function to extract and validate an article link candidate
 */
function extractArticleLinkCandidate($node, $baseUrl, $baseDomain, &$seenUrls, $categoryPatterns, $skipPatterns) {
    $href = $node->getAttribute('href');
    $linkText = trim($node->textContent);

    // Skip empty, javascript, anchor, and special protocol links
    if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
        return null;
    }
    if (preg_match('/^(tel:|mailto:|fax:|sms:|whatsapp:|skype:)/i', $href)) {
        return null;
    }

    // Resolve relative URLs
    $resolvedUrl = resolveUrl($baseUrl, $href);
    if (!$resolvedUrl) {
        return null;
    }

    // Check if already seen
    if (isset($seenUrls[$resolvedUrl])) {
        return null;
    }

    // Check if it's an internal link
    $parsedLink = parse_url($resolvedUrl);
    $linkDomain = $parsedLink['host'] ?? '';
    if ($linkDomain !== $baseDomain && !empty($linkDomain)) {
        return null;
    }

    $linkPath = strtolower($parsedLink['path'] ?? '');

    // Skip obvious non-article pages
    foreach ($skipPatterns as $skip) {
        if (strpos($linkPath, $skip) !== false) {
            return null;
        }
    }

    // Skip category/listing pages
    foreach ($categoryPatterns as $pattern) {
        if (strpos($linkPath, $pattern) !== false) {
            return null;
        }
    }

    // Skip file downloads
    if (preg_match('/\.(pdf|zip|doc|docx|xls|xlsx|ppt|pptx|jpg|jpeg|png|gif|mp3|mp4|avi|mov)$/i', $linkPath)) {
        return null;
    }

    // Skip pagination links
    if (preg_match('#/page-\d+\.html?$#i', $linkPath) || preg_match('#/page/\d+/?$#i', $linkPath)) {
        return null;
    }

    // Skip generic link text
    $lowerLinkText = strtolower($linkText);
    if (preg_match('/^(read more|view all|see all|more|learn more|click here|continue|load more|show more|view more)$/i', $lowerLinkText)) {
        $linkText = ''; // Clear generic text, will use title extraction
    }

    return [
        'url' => $resolvedUrl,
        'title' => $linkText ?: 'Article Page',
        'path' => $linkPath
    ];
}

/**
 * Extract article title from HTML content
 * Similar to extractProductTitle but looks for Article/BlogPosting schema
 */
function extractArticleTitle($html, $fallbackTitle = '') {
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    libxml_use_internal_errors(true);
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    // 1. Try Open Graph title (usually cleanest)
    $ogTitle = $xpath->query('//meta[@property="og:title"]/@content');
    if ($ogTitle && $ogTitle->length > 0) {
        $title = trim($ogTitle->item(0)->nodeValue);
        if (!empty($title) && strlen($title) > 3 && strlen($title) < 300) {
            return $title;
        }
    }

    // 2. Try JSON-LD Article/BlogPosting name or headline
    $scripts = $xpath->query('//script[@type="application/ld+json"]');
    if ($scripts) {
        foreach ($scripts as $script) {
            $json = @json_decode($script->textContent, true);
            if ($json) {
                // Handle @graph structure
                if (isset($json['@graph'])) {
                    foreach ($json['@graph'] as $item) {
                        $type = $item['@type'] ?? '';
                        if (in_array($type, ['Article', 'BlogPosting', 'NewsArticle', 'WebPage'])) {
                            if (isset($item['headline'])) {
                                return trim($item['headline']);
                            }
                            if (isset($item['name'])) {
                                return trim($item['name']);
                            }
                        }
                    }
                }
                // Direct Article/BlogPosting
                $type = $json['@type'] ?? '';
                if (in_array($type, ['Article', 'BlogPosting', 'NewsArticle', 'WebPage'])) {
                    if (isset($json['headline'])) {
                        return trim($json['headline']);
                    }
                    if (isset($json['name'])) {
                        return trim($json['name']);
                    }
                }
            }
        }
    }

    // 3. Try H1 tag (common for article pages)
    $h1 = $xpath->query('//h1');
    if ($h1 && $h1->length > 0) {
        $title = trim($h1->item(0)->textContent);
        // Filter out CSS/garbage - valid titles should be mostly alphanumeric with spaces
        if (!empty($title) && strlen($title) > 3 && strlen($title) < 300
            && !preg_match('/\{|\}|width:|height:|margin:|padding:/', $title)) {
            return $title;
        }
    }

    // 4. Try page title tag (last resort, might have site name appended)
    $titleTag = $xpath->query('//title');
    if ($titleTag && $titleTag->length > 0) {
        $title = trim($titleTag->item(0)->textContent);
        // Remove common site name patterns
        $title = preg_replace('/\s*[\|\-–—]\s*[^|\-–—]+$/', '', $title);
        if (!empty($title) && strlen($title) > 3 && strlen($title) < 300
            && !preg_match('/\{|\}|width:|height:|margin:|padding:/', $title)) {
            return $title;
        }
    }

    // 5. Use fallback, but clean it up
    if (!empty($fallbackTitle)) {
        // If fallback looks like CSS, extract URL slug instead
        if (preg_match('/\{|\}|width:|height:|margin:|padding:/', $fallbackTitle)) {
            return 'Article Page'; // Generic fallback
        }
        return $fallbackTitle;
    }

    return 'Article Page';
}

/**
 * Check if a title looks like a blog category/archive title rather than an article
 */
function looksLikeBlogCategoryTitle($title) {
    $categoryPatterns = [
        '/^(all|latest|recent)\s+(posts?|articles?|news|blogs?|stories)/i',
        '/^blog\s*(archive|index|home)?$/i',
        '/^news\s*(archive|index|home)?$/i',
        '/^articles?\s*(archive|index|listing)?$/i',
        '/\s+archives?$/i',
        '/^category:\s*/i',
        '/^tag:\s*/i',
        '/^posts?\s+tagged/i',
        '/^browse\s+(all|our|the)/i',
    ];

    foreach ($categoryPatterns as $pattern) {
        if (preg_match($pattern, $title)) {
            return true;
        }
    }

    return false;
}

/**
 * Find the main blog/articles page URL from navigation links
 */
function findBlogPageUrl($xpath, $baseUrl) {
    $parsedBase = parse_url($baseUrl);
    $baseDomain = $parsedBase['host'] ?? '';

    // Common blog page patterns
    $blogPatterns = [
        '/blog', '/articles', '/news', '/posts', '/stories',
        '/insights', '/resources', '/learn', '/guides'
    ];

    // Look for navigation links that match blog patterns
    $linkNodes = $xpath->query('//a[@href]');

    foreach ($linkNodes as $node) {
        $href = $node->getAttribute('href');
        $linkText = strtolower(trim($node->textContent));

        // Skip empty links
        if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
            continue;
        }

        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) {
            continue;
        }

        $parsedLink = parse_url($resolvedUrl);
        $linkDomain = $parsedLink['host'] ?? '';

        // Only internal links
        if ($linkDomain !== $baseDomain && !empty($linkDomain)) {
            continue;
        }

        $linkPath = strtolower($parsedLink['path'] ?? '');

        // Check for blog-related URL patterns
        foreach ($blogPatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                return $resolvedUrl;
            }
        }

        // Check for blog-related link text
        if (preg_match('/\b(blog|articles|news|posts|stories|insights|resources|learn)\b/i', $linkText)) {
            return $resolvedUrl;
        }
    }

    return null;
}

/**
 * Find the main shop/products page URL from navigation links
 */
function findShopPageUrl($xpath, $baseUrl) {
    $parsedBase = parse_url($baseUrl);
    $baseDomain = $parsedBase['host'] ?? '';

    // Common shop page patterns
    $shopPatterns = [
        '/shop', '/store', '/products', '/collections', '/catalog',
        '/all-products', '/our-products'
    ];

    // Look for navigation links that match shop patterns
    $linkNodes = $xpath->query('//a[@href]');

    foreach ($linkNodes as $node) {
        $href = $node->getAttribute('href');
        $linkText = strtolower(trim($node->textContent));

        // Skip empty links
        if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
            continue;
        }

        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) {
            continue;
        }

        $parsedLink = parse_url($resolvedUrl);
        $linkDomain = $parsedLink['host'] ?? '';

        // Only internal links
        if ($linkDomain !== $baseDomain && !empty($linkDomain)) {
            continue;
        }

        $linkPath = strtolower($parsedLink['path'] ?? '');

        // Check for shop-related URL patterns
        foreach ($shopPatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                return $resolvedUrl;
            }
        }

        // Check for shop-related link text
        if (preg_match('/\b(shop|products|store|browse|catalog|our products)\b/i', $linkText)) {
            return $resolvedUrl;
        }
    }

    return null;
}

/**
 * Discover product pages by trying to find XML sitemap and extracting product URLs
 */
function discoverProductsFromSitemap($baseUrl, $limit = 6) {
    $parsedBase = parse_url($baseUrl);
    $baseHost = $parsedBase['scheme'] . '://' . $parsedBase['host'];

    // First, try the sitemap index to find product sitemap
    $sitemapIndexUrls = [
        $baseHost . '/sitemap.xml',
        $baseHost . '/sitemap_index.xml',
        $baseHost . '/wp-sitemap.xml'
    ];

    // Direct product sitemap URLs to try (including Shopify pattern)
    $productSitemapUrls = [
        $baseHost . '/sitemap_products_1.xml',  // Shopify standard
        $baseHost . '/product-sitemap.xml',
        $baseHost . '/wp-sitemap-posts-product-1.xml'
    ];

    $productUrls = [];

    // First, check sitemap indexes for product sitemap references
    foreach ($sitemapIndexUrls as $indexUrl) {
        $fetchResult = fetchUrlSafe($indexUrl);
        if (!$fetchResult['success']) {
            continue;
        }

        $indexContent = $fetchResult['html'];

        // Look for product sitemap in the index (Shopify uses sitemap_products_1.xml)
        if (preg_match_all('/<loc>\s*([^<]*(product|products)[^<]*\.xml)\s*<\/loc>/i', $indexContent, $matches)) {
            foreach ($matches[1] as $productSitemapUrl) {
                // Fetch the product sitemap
                usleep(300000); // 300ms delay
                $subFetch = fetchUrlSafe($productSitemapUrl);
                if ($subFetch['success']) {
                    // Extract all URLs from product sitemap
                    if (preg_match_all('/<loc>\s*([^<]+)\s*<\/loc>/i', $subFetch['html'], $subMatches)) {
                        foreach ($subMatches[1] as $subUrl) {
                            $subUrl = trim($subUrl);
                            // Skip other XML files
                            if (strpos($subUrl, '.xml') !== false) {
                                continue;
                            }
                            // Skip gift cards
                            $path = parse_url($subUrl, PHP_URL_PATH);
                            if (preg_match('#/gift[-_]?card|/giftcard#i', $path)) {
                                continue;
                            }

                            // This is likely a product URL from the product sitemap
                            $productUrls[] = [
                                'url' => $subUrl,
                                'title' => ucwords(str_replace('-', ' ', basename($path))),
                                'path' => $path,
                                'score' => 5 // High score from sitemap
                            ];

                            if (count($productUrls) >= $limit) break 2;
                        }
                    }
                }
            }
        }

        // If no dedicated product sitemap, also look for /products/ URLs in the main sitemap
        if (empty($productUrls)) {
            if (preg_match_all('/<loc>\s*([^<]+\/products\/[^<]+)\s*<\/loc>/i', $indexContent, $matches)) {
                foreach ($matches[1] as $productUrl) {
                    $productUrl = trim($productUrl);
                    // Skip XML files
                    if (strpos($productUrl, '.xml') !== false) continue;
                    // Skip gift cards
                    if (preg_match('#/gift[-_]?card|/giftcard#i', $productUrl)) continue;

                    $path = parse_url($productUrl, PHP_URL_PATH);
                    $productUrls[] = [
                        'url' => $productUrl,
                        'title' => ucwords(str_replace('-', ' ', basename($path))),
                        'path' => $path,
                        'score' => 5
                    ];

                    if (count($productUrls) >= $limit) break;
                }
            }
        }

        if (!empty($productUrls)) {
            break;
        }
    }

    // If no products found from index, try direct product sitemap URLs
    if (empty($productUrls)) {
        foreach ($productSitemapUrls as $sitemapUrl) {
            $fetchResult = fetchUrlSafe($sitemapUrl);
            if (!$fetchResult['success']) {
                continue;
            }

            $sitemapContent = $fetchResult['html'];

            // Extract all URLs - prioritize /products/ URLs
            if (preg_match_all('/<loc>\s*([^<]+)\s*<\/loc>/i', $sitemapContent, $matches)) {
                foreach ($matches[1] as $url) {
                    $url = trim($url);
                    if (strpos($url, '.xml') !== false) {
                        continue;
                    }

                    $path = parse_url($url, PHP_URL_PATH);

                    // Prioritize actual product URLs (not collections)
                    if (strpos($path, '/products/') !== false) {
                        // Skip gift cards
                        if (preg_match('#/gift[-_]?card|/giftcard#i', $path)) continue;

                        $productUrls[] = [
                            'url' => $url,
                            'title' => ucwords(str_replace('-', ' ', basename($path))),
                            'path' => $path,
                            'score' => 5
                        ];

                        if (count($productUrls) >= $limit) break;
                    }
                }
            }

            if (!empty($productUrls)) {
                break;
            }
        }
    }

    // If still no products, check the main sitemap directly for /products/ URLs
    // This handles sites where the main sitemap.xml contains product URLs directly
    if (empty($productUrls)) {
        foreach ($sitemapIndexUrls as $sitemapUrl) {
            $fetchResult = fetchUrlSafe($sitemapUrl);
            if (!$fetchResult['success']) {
                continue;
            }

            $sitemapContent = $fetchResult['html'];

            // More robust extraction - find all loc tags and filter for /products/
            if (preg_match_all('/<loc>\s*([^<]+)\s*<\/loc>/i', $sitemapContent, $matches)) {
                foreach ($matches[1] as $url) {
                    $url = trim($url);
                    if (strpos($url, '.xml') !== false) continue;

                    $path = parse_url($url, PHP_URL_PATH);
                    if (!$path) continue;

                    // Look for /products/ URLs (Shopify pattern)
                    if (strpos($path, '/products/') !== false) {
                        // Skip gift cards
                        if (preg_match('#/gift[-_]?card|/giftcard#i', $path)) continue;

                        $productUrls[] = [
                            'url' => $url,
                            'title' => ucwords(str_replace('-', ' ', basename($path))),
                            'path' => $path,
                            'score' => 5
                        ];

                        if (count($productUrls) >= $limit) break 2;
                    }
                }
            }

            if (!empty($productUrls)) break;
        }
    }

    // If still no products, fall back to any URLs from the sitemap (non-collection)
    if (empty($productUrls)) {
        foreach ($productSitemapUrls as $sitemapUrl) {
            $fetchResult = fetchUrlSafe($sitemapUrl);
            if (!$fetchResult['success']) {
                continue;
            }

            if (preg_match_all('/<loc>\s*([^<]+)\s*<\/loc>/i', $fetchResult['html'], $matches)) {
                foreach ($matches[1] as $url) {
                    $url = trim($url);
                    if (strpos($url, '.xml') !== false) continue;
                    $path = parse_url($url, PHP_URL_PATH);
                    // Skip collection/category pages
                    if (strpos($path, '/collections/') !== false) continue;
                    if (strpos($path, '/category/') !== false) continue;

                    $productUrls[] = [
                        'url' => $url,
                        'title' => ucwords(str_replace('-', ' ', basename($path))),
                        'path' => $path,
                        'score' => 3
                    ];

                    if (count($productUrls) >= $limit) break;
                }
            }

            if (!empty($productUrls)) break;
        }
    }

    return array_slice($productUrls, 0, $limit);
}

/**
 * Discover category/collection pages from homepage
 * These pages contain lists of products we can extract
 */
function discoverCategoryPages($dom, $xpath, $baseUrl, $limit = 3) {
    $categoryPages = [];
    $parsedBase = parse_url($baseUrl);
    $baseDomain = $parsedBase['host'] ?? '';
    $seenUrls = [];

    // Patterns that indicate category/collection pages
    $categoryPatterns = [
        '/category/', '/categories/', '/collection/', '/collections/',
        '/product-category/', '/product_cat/', '/shop/', '/products/',
        '/catalog/', '/browse/', '/department/'
    ];

    $linkNodes = $xpath->query('//a[@href]');

    foreach ($linkNodes as $node) {
        if (count($categoryPages) >= $limit * 2) {
            break;
        }

        $href = $node->getAttribute('href');
        $linkText = trim($node->textContent);

        if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
            continue;
        }

        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) continue;

        $parsedLink = parse_url($resolvedUrl);
        $linkDomain = $parsedLink['host'] ?? '';

        if ($linkDomain !== $baseDomain && !empty($linkDomain)) continue;
        if (isset($seenUrls[$resolvedUrl])) continue;

        $linkPath = strtolower($parsedLink['path'] ?? '');
        $pathSegments = array_filter(explode('/', trim($linkPath, '/')));
        $pathDepth = count($pathSegments);

        // Skip root pages
        if ($pathDepth < 2) continue;

        // Skip if it looks like a single product (3+ segments with /shop/)
        if ($pathDepth >= 3 && strpos($linkPath, '/shop/') !== false) continue;

        // Check if URL matches category patterns
        $isCategory = false;
        $score = 0;

        foreach ($categoryPatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                $isCategory = true;
                $score += 3;
                break;
            }
        }

        // Check for category-like last segment (plural, no numbers)
        $lastSegment = end($pathSegments);
        if ($lastSegment && preg_match('/s$/', $lastSegment) && !preg_match('/\d/', $lastSegment)) {
            $score += 2;
            $isCategory = true;
        }

        // Check ancestor elements for category indicators
        $ancestor = $node->parentNode;
        $level = 0;
        while ($ancestor && $level < 3) {
            if ($ancestor instanceof DOMElement) {
                $class = $ancestor->getAttribute('class') ?? '';
                if (preg_match('/\b(category|collection|menu|nav)\b/i', $class)) {
                    $score += 1;
                    $isCategory = true;
                }
            }
            $ancestor = $ancestor->parentNode;
            $level++;
        }

        if ($isCategory && $score >= 2) {
            $seenUrls[$resolvedUrl] = true;
            $categoryPages[] = [
                'url' => $resolvedUrl,
                'title' => $linkText ?: basename($linkPath),
                'score' => $score
            ];
        }
    }

    // Sort by score
    usort($categoryPages, function($a, $b) {
        return $b['score'] - $a['score'];
    });

    return array_slice($categoryPages, 0, $limit);
}

/**
 * Check if a title looks like a category page title rather than a product
 */
function looksLikeCategoryTitle($title) {
    $title = strtolower(trim($title));

    // Common category page title patterns
    $categoryPatterns = [
        '/^shop\s+(all|our|the)/i',           // "Shop all...", "Shop our..."
        '/^browse\s+(all|our|the)/i',         // "Browse all..."
        '/^view\s+(all|our|the)/i',           // "View all..."
        '/^all\s+\w+/i',                      // "All Products", "All Grills"
        '/\s+collection$/i',                  // "...Collection"
        '/\s+category$/i',                    // "...Category"
        '/^(grills|smokers|accessories|outdoor\s+kitchen)/i',  // Generic category names
        '/products?\s*$/i',                   // Ends with "Products" or "Product"
        '/^our\s+\w+$/i',                     // "Our Products", "Our Grills"
    ];

    foreach ($categoryPatterns as $pattern) {
        if (preg_match($pattern, $title)) {
            return true;
        }
    }

    return false;
}

/**
 * Check if a product should be skipped for audit purposes
 * (e.g., gift cards, warranties, subscriptions)
 */
function shouldSkipProduct($title, $url = '') {
    $titleLower = strtolower(trim($title));
    $urlLower = strtolower($url);

    // Skip gift cards
    if (preg_match('/gift\s*card/i', $titleLower) || preg_match('#/gift[-_]?card#i', $urlLower)) {
        return true;
    }

    // Skip e-gift cards
    if (preg_match('/e-?gift/i', $titleLower)) {
        return true;
    }

    // Skip warranties and protection plans
    if (preg_match('/warranty|protection\s+plan|extended\s+coverage/i', $titleLower)) {
        return true;
    }

    // Skip subscriptions
    if (preg_match('/subscription|monthly\s+box/i', $titleLower)) {
        return true;
    }

    return false;
}

/**
 * Normalize a product URL for deduplication
 * Strips query parameters and fragments that typically indicate variations
 */
function normalizeProductUrl($url) {
    $parsed = parse_url($url);

    // Build base URL without query string or fragment
    $normalized = '';
    if (isset($parsed['scheme'])) {
        $normalized .= $parsed['scheme'] . '://';
    }
    if (isset($parsed['host'])) {
        $normalized .= $parsed['host'];
    }
    if (isset($parsed['path'])) {
        $normalized .= $parsed['path'];
    }

    // Remove trailing slashes for consistency
    $normalized = rtrim($normalized, '/');

    return strtolower($normalized);
}

/**
 * Normalize a product title for deduplication
 * Strips common variation suffixes and normalizes whitespace
 */
function normalizeProductTitle($title) {
    // Convert to lowercase
    $normalized = strtolower(trim($title));

    // Remove common variation indicators
    // Pattern: "Product Name - Color" or "Product Name | Size" etc.
    $normalized = preg_replace('/\s*[-|–—]\s*(color|size|variant|option)?\s*:?\s*[^|–—-]+$/i', '', $normalized);

    // Remove size indicators like "- Small", "- XL", "- 6.5"
    $normalized = preg_replace('/\s*[-|]\s*(xs|s|m|l|xl|xxl|2xl|3xl|\d+(\.\d+)?)\s*$/i', '', $normalized);

    // Normalize whitespace
    $normalized = preg_replace('/\s+/', ' ', $normalized);

    return trim($normalized);
}

/**
 * Extract actual product title from HTML
 * Tries multiple sources: OG title, JSON-LD, H1, page title
 */
function extractProductTitle($html, $fallbackTitle = '') {
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    libxml_use_internal_errors(true);
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    // 1. Try Open Graph title (usually cleanest)
    $ogTitle = $xpath->query('//meta[@property="og:title"]/@content');
    if ($ogTitle && $ogTitle->length > 0) {
        $title = trim($ogTitle->item(0)->nodeValue);
        if (!empty($title) && strlen($title) > 3 && strlen($title) < 200) {
            return $title;
        }
    }

    // 2. Try JSON-LD Product name
    $scripts = $xpath->query('//script[@type="application/ld+json"]');
    if ($scripts) {
        foreach ($scripts as $script) {
            $json = @json_decode($script->textContent, true);
            if ($json) {
                // Handle @graph structure
                if (isset($json['@graph'])) {
                    foreach ($json['@graph'] as $item) {
                        if (isset($item['@type']) && $item['@type'] === 'Product' && isset($item['name'])) {
                            return trim($item['name']);
                        }
                    }
                }
                // Direct Product
                if (isset($json['@type']) && $json['@type'] === 'Product' && isset($json['name'])) {
                    return trim($json['name']);
                }
            }
        }
    }

    // 3. Try H1 tag (common for product pages)
    $h1 = $xpath->query('//h1');
    if ($h1 && $h1->length > 0) {
        $title = trim($h1->item(0)->textContent);
        // Filter out CSS/garbage - valid titles should be mostly alphanumeric with spaces
        if (!empty($title) && strlen($title) > 3 && strlen($title) < 200
            && !preg_match('/\{|\}|width:|height:|margin:|padding:/', $title)) {
            return $title;
        }
    }

    // 4. Try page title tag (last resort, might have site name appended)
    $titleTag = $xpath->query('//title');
    if ($titleTag && $titleTag->length > 0) {
        $title = trim($titleTag->item(0)->textContent);
        // Remove common site name patterns
        $title = preg_replace('/\s*[\|\-–—]\s*[^|\-–—]+$/', '', $title);
        if (!empty($title) && strlen($title) > 3 && strlen($title) < 200
            && !preg_match('/\{|\}|width:|height:|margin:|padding:/', $title)) {
            return $title;
        }
    }

    // 5. Use fallback, but clean it up
    if (!empty($fallbackTitle)) {
        // If fallback looks like CSS, extract URL slug instead
        if (preg_match('/\{|\}|width:|height:|margin:|padding:/', $fallbackTitle)) {
            return 'Product Page'; // Generic fallback
        }
        return $fallbackTitle;
    }

    return 'Product Page';
}

/**
 * Extract candidate page links from a listing page
 * Does NOT try to guess page types - just gathers links from product-like containers
 * PageClassifier will determine actual page type when each candidate is fetched
 */
function extractCandidateLinks($dom, $xpath, $pageUrl, $limit = 12) {
    $candidates = [];
    $parsedBase = parse_url($pageUrl);
    $baseDomain = $parsedBase['host'] ?? '';
    $seenUrls = [];

    // Look for links inside product-like containers (various platforms/themes)
    $containerQueries = [
        // PRIORITY: Direct links to /products/ (Shopify standard)
        '//a[contains(@href, "/products/")]',
        // Amazon/Revolve style: /dp/ pattern
        '//a[contains(@href, "/dp/")]',
        // Monoprice style: /product/ID (singular, numeric)
        '//a[contains(@href, "/product/")]',
        // Beautylish style: /s/product-name
        '//a[starts-with(@href, "/s/")]',
        // Goldbelly style: /foods/
        '//a[contains(@href, "/foods/")]',
        // WooCommerce
        '//li[contains(@class, "product")]//a[@href]',
        '//*[contains(@class, "woocommerce-LoopProduct")]//a[@href]',
        // Shopify - various theme patterns
        '//*[contains(@class, "product-card")]//a[@href]',
        '//*[contains(@class, "product-item")]//a[@href]',
        '//*[contains(@class, "product-tile")]//a[@href]',
        '//*[contains(@class, "grid-product")]//a[@href]',
        '//*[contains(@class, "collection-product")]//a[@href]',
        '//*[contains(@class, "grid__item")]//a[@href]',
        '//*[contains(@class, "card--product")]//a[@href]',
        '//*[contains(@class, "card-product")]//a[@href]',
        '//*[contains(@class, "product__card")]//a[@href]',
        '//*[contains(@class, "product-block")]//a[@href]',
        '//*[contains(@class, "collection__item")]//a[@href]',
        '//*[contains(@class, "collection-item")]//a[@href]',
        // Magento
        '//*[contains(@class, "product-item-info")]//a[@href]',
        '//*[contains(@class, "product-item-photo")]',
        '//*[contains(@class, "product-item-link")]',
        '//li[contains(@class, "product-item")]//a[@href]',
        '//*[contains(@class, "products-grid")]//a[@href]',
        '//*[contains(@class, "products-list")]//a[@href]',
        // Generic product containers
        '//*[contains(@class, "product-grid")]//a[@href]',
        '//*[contains(@class, "product-box")]//a[@href]',
        '//*[contains(@class, "product-thumb")]//a[@href]',
        '//*[contains(@class, "product-image")]//a[@href]',
        // Revolve-specific patterns
        '//*[contains(@class, "product-img")]//a[@href]',
        '//*[contains(@class, "plp-product")]//a[@href]',
        '//*[contains(@class, "product-name")]//a[@href]',
        '//*[contains(@class, "product-link")]//a[@href]',
        '//a[contains(@class, "product-link")]',
        // Data attributes (common in React/Vue stores)
        '//*[@data-product-id]//a[@href]',
        '//*[@data-product]//a[@href]',
        '//*[@data-product-handle]//a[@href]',
        '//*[@data-code]//a[@href]',
        '//*[@data-sku]//a[@href]',
        // Generic cards/items
        '//*[contains(@class, "shop-item")]//a[@href]',
        '//*[contains(@class, "store-item")]//a[@href]',
        '//*[contains(@class, "item-card")]//a[@href]',
        '//*[contains(@class, "card") and contains(@class, "product")]//a[@href]',
        // Schema.org markup
        '//*[@itemtype and contains(@itemtype, "Product")]//a[@href]',
        // Category/collection links (we'll classify these later)
        '//a[contains(@href, "/collections/")]',
        '//a[contains(@href, "/category/")]',
        '//a[contains(@href, "/product-category/")]'
    ];

    foreach ($containerQueries as $query) {
        $nodes = @$xpath->query($query);
        if ($nodes && $nodes->length > 0) {
            foreach ($nodes as $node) {
                if (count($candidates) >= $limit) break 2;

                $href = $node->getAttribute('href');
                if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') continue;
                // Skip tel:, mailto:, and other non-http protocols
                if (preg_match('/^(tel:|mailto:|fax:|sms:|whatsapp:|skype:)/i', $href)) continue;
                // Skip add-to-cart links
                if (preg_match('/add[-_]?to[-_]?cart|cart.*add|\?add=/i', $href)) continue;

                $resolvedUrl = resolveUrl($pageUrl, $href);
                if (!$resolvedUrl) continue;

                $parsedLink = parse_url($resolvedUrl);
                if (($parsedLink['host'] ?? '') !== $baseDomain) continue;
                if (isset($seenUrls[$resolvedUrl])) continue;

                $linkPath = strtolower($parsedLink['path'] ?? '');

                // Skip obvious non-content URLs
                if (preg_match('#^/(cart|checkout|account|login|register|wp-admin|wp-content|my-account)/?#i', $linkPath)) continue;
                if ($linkPath === '/' || $linkPath === '') continue;

                // Skip gift cards - they're not real products for audit purposes
                if (preg_match('#/gift[-_]?card|/giftcard#i', $linkPath)) continue;

                // Get link text for title
                $linkText = trim($node->textContent);
                if (empty($linkText) || strlen($linkText) < 2) {
                    $parent = $node->parentNode;
                    if ($parent) {
                        $titleNode = $xpath->query('.//*[contains(@class, "title") or contains(@class, "name") or contains(@class, "heading")]', $parent)->item(0);
                        if ($titleNode) {
                            $linkText = trim($titleNode->textContent);
                        }
                    }
                }

                // Skip generic nav links
                if (preg_match('/^(view all|shop all|see all|browse all|show more|load more|add to cart|home|menu)$/i', $linkText)) {
                    continue;
                }

                $seenUrls[$resolvedUrl] = true;
                $lastSegment = basename(rtrim($linkPath, '/'));

                $candidates[] = [
                    'url' => $resolvedUrl,
                    'title' => $linkText ?: ucwords(str_replace('-', ' ', $lastSegment)),
                    'path' => $linkPath,
                    'source' => 'container'
                ];
            }
        }
    }

    // ALWAYS scan ALL internal links - we can't rely on URL structure
    // Some sites use flat URLs (e.g., grillio.com/product-name instead of /products/product-name)
    // The PageClassifier will determine what type of page each link leads to
    $allLinks = $xpath->query('//a[@href]');
    if ($allLinks) {
        $productLikeLinks = [];  // Links that look like they might be products
        $otherLinks = [];        // Other internal links

        foreach ($allLinks as $node) {
            $href = $node->getAttribute('href');
            if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') continue;
            // Skip tel:, mailto:, and other non-http protocols
            if (preg_match('/^(tel:|mailto:|fax:|sms:|whatsapp:|skype:)/i', $href)) continue;
            if (preg_match('/add[-_]?to[-_]?cart|cart.*add|\?add=/i', $href)) continue;

            $resolvedUrl = resolveUrl($pageUrl, $href);
            if (!$resolvedUrl) continue;

            $parsedLink = parse_url($resolvedUrl);
            if (($parsedLink['host'] ?? '') !== $baseDomain) continue;
            if (isset($seenUrls[$resolvedUrl])) continue;

            $linkPath = strtolower($parsedLink['path'] ?? '');

            // Must have a path
            if ($linkPath === '/' || $linkPath === '' || empty($linkPath)) continue;

            // Skip obvious non-content URLs (exact matches for root-level utility pages)
            if (preg_match('#^/(cart|checkout|account|login|register|wp-admin|wp-content|my-account|cdn|assets|static|css|js|images|img|fonts|api|ajax|search|page|tag|author|feed|rss|sitemap|robots|favicon|\.well-known|catalogsearch|customer|wishlist|review|contact|about|privacy|terms|shipping|returns|faq|help)/?$#i', $linkPath)) continue;

            // Skip file extensions that aren't pages (but allow .html, .htm, .php, .asp)
            if (preg_match('/\.(jpg|jpeg|png|gif|svg|webp|ico|pdf|css|js|xml|json|woff|woff2|ttf|eot|zip|rar|exe|dmg)$/i', $linkPath)) continue;

            // Skip pagination and filter URLs
            if (preg_match('/[?&](p|page|price|sort|order|filter|limit|dir|mode)=/i', $resolvedUrl)) continue;

            // Skip gift cards - they're not real products for audit purposes
            if (preg_match('#/gift[-_]?card|/giftcard#i', $linkPath)) continue;

            $linkText = trim($node->textContent);

            // Skip very short or generic text
            if (strlen($linkText) < 2) continue;
            if (preg_match('/^(home|menu|close|open|toggle|search|×|←|→|‹|›|\d+|view all|shop all|see all|show all|load more)$/i', $linkText)) continue;

            $seenUrls[$resolvedUrl] = true;
            $lastSegment = basename(rtrim($linkPath, '/'));
            // Remove .html/.htm extension for analysis
            $lastSegmentClean = preg_replace('/\.(html?|php|aspx?)$/i', '', $lastSegment);

            // Heuristic: Product URLs often have long slugs with multiple hyphens (product names)
            $hyphenCount = substr_count($lastSegmentClean, '-');
            $looksLikeProduct = $hyphenCount >= 3 || strlen($lastSegmentClean) > 30;

            // Also detect SKU-like endings (e.g., /P500VXRSIBPSS.html, /57569.html)
            if (preg_match('/\/[A-Z0-9]{4,}\.html?$/i', $linkPath) || preg_match('/\/\d{4,}\.html?$/i', $linkPath)) {
                $looksLikeProduct = true;
            }

            // Heuristic: Category URLs are often short single words or have "category" patterns
            // But /products/product-name is a PRODUCT, not a category!
            $looksLikeCategory = preg_match('#^/(category|categories|collections?|shop|foods|restaurants|spotlight|browse|[a-z-]+grills|[a-z-]+smokers|outdoor-kitchens|accessories)/?$#i', $linkPath)
                || preg_match('#/(category|categories|collections|foods|restaurants|spotlight)/[^/]+/?$#i', $linkPath)  // /collections/mens (no deeper path)
                || preg_match('#/page-\d+\.html?$#i', $linkPath);  // Pagination pages like /page-1.html

            // URLs like /products/product-name are definitely products, not categories
            if (preg_match('#/products/[^/]+#i', $linkPath)) {
                $looksLikeProduct = true;
                $looksLikeCategory = false;
            }

            // Goldbelly-style: /vendor-name/product-name (2 segments, both descriptive)
            // If 2 segments and second segment is long with many hyphens, likely a product
            $pathSegments = array_filter(explode('/', trim($linkPath, '/')));
            if (count($pathSegments) == 2) {
                $firstSeg = $pathSegments[0] ?? '';
                $secondSeg = $pathSegments[1] ?? '';
                // If second segment has 3+ hyphens and is > 15 chars, likely a product name
                if (substr_count($secondSeg, '-') >= 3 && strlen($secondSeg) > 15) {
                    // But not if first segment is a known category type
                    if (!preg_match('/^(collections?|categories?|foods|restaurants|spotlight|browse|shop)$/i', $firstSeg)) {
                        $looksLikeProduct = true;
                        $looksLikeCategory = false;
                    }
                }
            }

            $linkData = [
                'url' => $resolvedUrl,
                'title' => $linkText ?: ucwords(str_replace('-', ' ', $lastSegment)),
                'path' => $linkPath,
                'looksLikeProduct' => $looksLikeProduct,
                'looksLikeCategory' => $looksLikeCategory,
                'source' => 'full_link_scan'
            ];

            // Prioritize links that look like products
            if ($looksLikeProduct && !$looksLikeCategory) {
                $productLikeLinks[] = $linkData;
            } else {
                $otherLinks[] = $linkData;
            }
        }

        // Merge: container matches first, then product-like links, then other links
        $candidates = array_merge($candidates, $productLikeLinks, $otherLinks);
    }

    // Remove duplicates and limit results
    $seen = [];
    $uniqueCandidates = [];
    foreach ($candidates as $c) {
        if (!isset($seen[$c['url']])) {
            $seen[$c['url']] = true;
            $uniqueCandidates[] = $c;
        }
    }

    return array_slice($uniqueCandidates, 0, $limit);
}

/**
 * Extract product links via regex from raw HTML
 * This catches links embedded in JSON, script tags, or other places not visible in DOM
 * Particularly useful for JS-rendered sites like Shopify stores
 */
function extractProductLinksViaRegex($html, $pageUrl, $limit = 20) {
    $candidates = [];
    $parsedBase = parse_url($pageUrl);
    $baseDomain = $parsedBase['host'] ?? '';
    $baseScheme = $parsedBase['scheme'] ?? 'https';
    $seenUrls = [];

    // First, try to extract product data from JSON-LD or embedded JSON
    // Look for Shopify's product JSON which contains handles
    if (preg_match_all('/"handle"\s*:\s*"([a-zA-Z0-9][a-zA-Z0-9_-]{3,80})"/', $html, $handleMatches)) {
        foreach ($handleMatches[1] as $handle) {
            if (count($candidates) >= $limit) break;

            // Skip common non-product handles
            if (in_array($handle, ['page', 'collection', 'cart', 'checkout', 'account', 'search'])) continue;
            if (preg_match('/^(all|new|sale|featured|best|top|homepage|home|main|default)$/i', $handle)) continue;

            $path = '/products/' . $handle;
            if (isset($seenUrls[$path])) continue;

            $fullUrl = $baseScheme . '://' . $baseDomain . $path;
            $seenUrls[$path] = true;
            $seenUrls[$fullUrl] = true;

            $title = ucwords(str_replace(['-', '_'], ' ', $handle));
            $candidates[] = [
                'url' => $fullUrl,
                'title' => $title,
                'path' => $path,
                'source' => 'json_handle'
            ];
        }
    }

    // Patterns to find product URLs in the raw HTML
    // These patterns match various formats used by e-commerce platforms
    $patterns = [
        // Shopify standard: /products/product-handle (in quotes or as href)
        '#["\'](?:https?://[^"\']*)?(/products/[a-zA-Z0-9][a-zA-Z0-9_-]{3,80})(?:\?[^"\']*)?["\']#i',
        // Escaped slashes in JSON: \/products\/product-handle
        '#\\\\/products\\\\/([a-zA-Z0-9][a-zA-Z0-9_-]{3,80})#i',
        // JSON format: "url": "/products/..."
        '#"(?:url|href|link|path)"\s*:\s*"(?:\\\\)?/?products/([a-zA-Z0-9][a-zA-Z0-9_-]{3,80})"#i',
        // data-product-url or similar attributes
        '#data-[a-z-]*(?:url|href|link)\s*=\s*["\'][^"\']*(/products/[a-zA-Z0-9][a-zA-Z0-9_-]{3,80})["\']#i',
        // Revolve/Amazon style: /dp/PRODUCTCODE or /brand/product/dp/CODE
        '#["\'](?:https?://[^"\']*)?(/[^"\']*?/dp/[A-Z0-9-]{4,20})["\']#i',
        // Monoprice style: /product/12345 (numeric ID)
        '#["\'](?:https?://[^"\']*)?(/product/\d{3,10})["\']#i',
        // Beautylish/short product: /s/product-name or /p/product-name
        '#["\'](?:https?://[^"\']*)?(/s/[a-zA-Z0-9][a-zA-Z0-9_-]{5,80})(?:\?[^"\']*)?["\']#i',
        // Product with SKU in path: /p/SKU or /item/SKU
        '#["\'](?:https?://[^"\']*)?(/(?:p|item|sku)/[A-Z0-9-]{4,20})["\']#i',
        // Goldbelly style: /vendor-name/product-name (2 segments, descriptive names)
        // Match paths like /hug-in-a-mug/hot-cocoa-bombs where product has 3+ hyphens
        '#["\'](?:https?://[^"\']*)?(/[a-zA-Z][a-zA-Z0-9-]{2,40}/[a-zA-Z][a-zA-Z0-9-]{8,60})(?:\?[^"\']*)?["\']#i',
    ];

    foreach ($patterns as $patternIndex => $pattern) {
        if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (count($candidates) >= $limit) break 2;

                $path = $match[1];

                // For escaped JSON patterns that capture just the handle, add /products/
                if ($patternIndex == 1 || $patternIndex == 2) {
                    if (strpos($path, '/') !== 0) {
                        $path = '/products/' . $path;
                    }
                }

                // Clean up the path - remove query params and trailing slashes
                $path = preg_replace('/\?.*$/', '', $path);
                $path = rtrim($path, '/');

                // Skip if already seen
                if (isset($seenUrls[$path])) continue;

                // Skip very short paths (likely not real products)
                if (strlen($path) < 10) continue;

                // Skip paths that look like collections or category pages
                if (preg_match('#^/products/?$#i', $path)) continue;

                // Skip category/editorial/content pages masquerading as products
                if (preg_match('#/products/(editorial|content|category|collection|all|new|sale|featured)#i', $path)) continue;

                // Skip protection plans, gift cards, etc.
                if (preg_match('#(gift[-_]?card|package[-_]?protection|shipping[-_]?protection|warranty)#i', $path)) continue;

                // Build full URL
                $fullUrl = $baseScheme . '://' . $baseDomain . $path;

                if (isset($seenUrls[$fullUrl])) continue;
                $seenUrls[$fullUrl] = true;
                $seenUrls[$path] = true;

                // Extract product name from path for title
                $segments = explode('/', trim($path, '/'));
                $productSlug = end($segments);
                // For /dp/CODE patterns, use the code as title
                if (preg_match('#/dp/([A-Z0-9-]+)$#i', $path, $dpMatch)) {
                    $title = 'Product ' . $dpMatch[1];
                } else {
                    $title = ucwords(str_replace(['-', '_'], ' ', $productSlug));
                }

                $candidates[] = [
                    'url' => $fullUrl,
                    'title' => $title,
                    'path' => $path,
                    'source' => 'regex_extraction'
                ];
            }
        }
    }

    return $candidates;
}

/**
 * Discover product pages for e-commerce sites
 * Returns candidate URLs that will be validated when fetched
 */
function discoverProductPages($dom, $xpath, $baseUrl, $limit = 3) {
    $candidatePages = [];
    $parsedBase = parse_url($baseUrl);
    $baseDomain = $parsedBase['host'] ?? '';
    $baseScheme = $parsedBase['scheme'] ?? 'https';

    // URL patterns that suggest a single product page
    $productPatterns = [
        '/product/', '/item/', '/p/', '/dp/', '/gp/product/'
    ];

    // URL patterns that suggest category/collection pages - these are ALWAYS categories
    $categoryPatterns = [
        '/category/', '/categories/', '/collection/', '/collections/', '/catalog/',
        '/browse/', '/search/', '/tag/', '/tags/', '/brand/', '/brands/',
        '/product-category/', '/product_cat/', '/product-tag/',
        '/type/', '/types/', '/style/', '/styles/', '/department/', '/departments/'
    ];

    // Patterns that indicate category pages when at shallow depth (1-2 segments after base)
    $shallowCategoryPatterns = [
        'uncategorized', 'all-products', 'featured', 'sale', 'new-arrivals',
        'best-sellers', 'clearance'
    ];

    $linkNodes = $xpath->query('//a[@href]');
    $seenUrls = [];

    foreach ($linkNodes as $node) {
        if (count($candidatePages) >= ($limit * 4)) { // Get more candidates than needed
            break;
        }

        $href = $node->getAttribute('href');
        $linkText = trim($node->textContent);

        // Skip empty, javascript, and anchor links
        if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
            continue;
        }

        // Resolve relative URLs
        $resolvedUrl = resolveUrl($baseUrl, $href);
        if (!$resolvedUrl) {
            continue;
        }

        // Check if it's an internal link
        $parsedLink = parse_url($resolvedUrl);
        $linkDomain = $parsedLink['host'] ?? '';

        if ($linkDomain !== $baseDomain && !empty($linkDomain)) {
            continue; // Skip external links
        }

        // Skip if already seen
        if (isset($seenUrls[$resolvedUrl])) {
            continue;
        }

        $linkPath = strtolower($parsedLink['path'] ?? '');

        // Count path segments (filter out empty segments)
        $pathSegments = array_filter(explode('/', trim($linkPath, '/')));
        $pathDepth = count($pathSegments);

        // Skip obvious category/collection pages
        $isCategory = false;
        foreach ($categoryPatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                $isCategory = true;
                break;
            }
        }
        if ($isCategory) {
            continue;
        }

        // Skip root-level shop/products pages (e.g., /shop/ or /products/ with no product name)
        if (preg_match('#^/(shop|products|store|catalog|all)/?$#', $linkPath)) {
            continue;
        }

        // Check if last segment looks like a category name
        $lastSegment = end($pathSegments);
        if ($lastSegment) {
            // Skip common category page patterns in the last segment
            foreach ($shallowCategoryPatterns as $catPattern) {
                if (strpos($lastSegment, $catPattern) !== false) {
                    $isCategory = true;
                    break;
                }
            }
        }
        if ($isCategory) {
            continue;
        }

        // Check if this looks like a product page
        $isProduct = false;
        $score = 0;

        // Check URL patterns - /product/something is strong signal
        foreach ($productPatterns as $pattern) {
            if (strpos($linkPath, $pattern) !== false) {
                $score += 4; // Strong signal
                $isProduct = true;
                break;
            }
        }

        // Deep URL paths are more likely to be products
        // /shop/category/product-name/ = 3 segments = likely product
        // /shop/category/subcategory/product-name/ = 4 segments = very likely product
        if ($pathDepth >= 3) {
            $score += 3; // Strong signal for deep URLs
            $isProduct = true;
        } elseif ($pathDepth == 2) {
            // /shop/product-name or /something/item-name - could be product or category
            // Check if the last segment looks product-like (specific) vs category-like (generic)
            if ($lastSegment) {
                // Products often have: numbers, specific descriptors, model codes
                if (preg_match('/\d/', $lastSegment)) {
                    $score += 2; // Has numbers - likely a product (model number, size, etc.)
                    $isProduct = true;
                }
                // Long slugs with many hyphens tend to be product names
                $hyphenCount = substr_count($lastSegment, '-');
                if ($hyphenCount >= 3) {
                    $score += 1; // Descriptive name like "3-drawer-outdoor-cabinet"
                    $isProduct = true;
                }
                // Categories often end in 's' (plural) with no numbers
                if (preg_match('/s$/', $lastSegment) && !preg_match('/\d/', $lastSegment) && $hyphenCount <= 1) {
                    $score -= 2; // Likely a category like "grills", "cabinets", "accessories"
                }
            }
        }

        // Check for Product schema and product classes on ancestor elements (up to 5 levels)
        $ancestor = $node->parentNode;
        $ancestorLevel = 0;
        $foundProductIndicator = false;

        while ($ancestor && $ancestorLevel < 5 && !$foundProductIndicator) {
            if ($ancestor instanceof DOMElement) {
                $itemtype = $ancestor->getAttribute('itemtype') ?? '';
                if (stripos($itemtype, 'Product') !== false) {
                    $score += 3;
                    $isProduct = true;
                    $foundProductIndicator = true;
                }

                // Check class names for product indicators
                $elemClass = $ancestor->getAttribute('class') ?? '';

                // WooCommerce specific classes (strong signal)
                if (preg_match('/\btype-product\b/i', $elemClass) ||
                    preg_match('/\bpost-type-product\b/i', $elemClass) ||
                    preg_match('/\bwc-block-grid__product\b/i', $elemClass) ||
                    preg_match('/\bwoocommerce-LoopProduct\b/i', $elemClass) ||
                    preg_match('/\bproduct-type-\w+\b/i', $elemClass)) {
                    $score += 2; // Reduced from 3 - class alone doesn't mean it's a product URL
                    $isProduct = true;
                    $foundProductIndicator = true;
                }

                // Generic product classes
                if (preg_match('/\bproduct-item\b/i', $elemClass) ||
                    preg_match('/\bproduct-card\b/i', $elemClass) ||
                    preg_match('/\bproduct-grid-item\b/i', $elemClass) ||
                    preg_match('/\bshop-item\b/i', $elemClass)) {
                    $score += 1; // Reduced - these often appear on category pages too
                    $isProduct = true;
                    $foundProductIndicator = true;
                }

                // Single word "product" class (weaker signal)
                if (preg_match('/\bproduct\b/i', $elemClass) && !preg_match('/\bproducts\b/i', $elemClass)) {
                    $score += 1;
                    $isProduct = true;
                }
            }
            $ancestor = $ancestor->parentNode;
            $ancestorLevel++;
        }

        // Check if link text suggests a product (not "View All", "Shop Now", etc.)
        $lowerLinkText = strtolower($linkText);
        if (!empty($linkText) && strlen($linkText) > 3 && strlen($linkText) < 150) {
            if (!preg_match('/^(view all|shop all|see all|browse|more|shop now|add to cart|buy now|shop|view|all)/i', $lowerLinkText)) {
                $score += 1;
            }
        }

        // If score is at least 2 and we think it's a product, include it
        if ($isProduct && $score >= 2) {
            $seenUrls[$resolvedUrl] = true;
            $candidatePages[] = [
                'url' => $resolvedUrl,
                'title' => $linkText ?: 'Product Page',
                'path' => $parsedLink['path'] ?? '',
                'score' => $score,
                'pathDepth' => $pathDepth
            ];
        }
    }

    // Sort by score (and prefer deeper URLs as tiebreaker)
    usort($candidatePages, function($a, $b) {
        if ($b['score'] !== $a['score']) {
            return $b['score'] - $a['score'];
        }
        return ($b['pathDepth'] ?? 0) - ($a['pathDepth'] ?? 0);
    });

    return array_slice($candidatePages, 0, $limit);
}

/**
 * Validate that a page is actually an article page
 * Uses the PageClassifier weighted scoring engine
 * Returns true if it appears to be an article/blog post
 */
function isValidArticlePage($html, $dom, $xpath, $url = '') {
    $classifier = new PageClassifier($html, $url);
    $result = $classifier->classify();

    // Return true if classified as article with sufficient confidence
    if ($result['type'] === 'article') {
        return true;
    }

    // Edge case: if article score is close to threshold
    if ($result['scores']['article'] >= 50) {
        return true;
    }

    return false;
}

/**
 * Extract date information from an article page
 */
function extractArticleDateInfo($dom, $xpath, $html) {
    $result = [
        'hasPublishDate' => false,
        'hasLastUpdated' => false,
        'publishDate' => null,
        'lastUpdated' => null,
        'publishDateSource' => null
    ];

    // Check JSON-LD for dates
    if (preg_match('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/si', $html, $matches)) {
        $jsonContent = $matches[1];
        if (preg_match('/"datePublished"\s*:\s*"([^"]+)"/i', $jsonContent, $dateMatch)) {
            $result['hasPublishDate'] = true;
            $result['publishDate'] = $dateMatch[1];
            $result['publishDateSource'] = 'schema';
        }
        if (preg_match('/"dateModified"\s*:\s*"([^"]+)"/i', $jsonContent, $modMatch)) {
            $result['hasLastUpdated'] = true;
            $result['lastUpdated'] = $modMatch[1];
        }
    }

    // Check meta tags
    if (!$result['hasPublishDate']) {
        $metaDate = $xpath->query('//meta[@property="article:published_time"]/@content');
        if ($metaDate && $metaDate->length > 0) {
            $result['hasPublishDate'] = true;
            $result['publishDate'] = $metaDate->item(0)->nodeValue;
            $result['publishDateSource'] = 'meta';
        }
    }

    // Check for visible date elements
    if (!$result['hasPublishDate']) {
        $dateElements = $xpath->query('//*[@itemprop="datePublished"] | //time[@datetime] | //*[contains(@class, "publish-date")] | //*[contains(@class, "post-date")] | //*[contains(@class, "entry-date")]');
        if ($dateElements && $dateElements->length > 0) {
            $dateEl = $dateElements->item(0);
            $dateValue = $dateEl->getAttribute('datetime') ?: $dateEl->getAttribute('content') ?: trim($dateEl->textContent);
            if (!empty($dateValue)) {
                $result['hasPublishDate'] = true;
                $result['publishDate'] = $dateValue;
                $result['publishDateSource'] = 'visible';
            }
        }
    }

    // Check for last updated
    if (!$result['hasLastUpdated']) {
        $updatedElements = $xpath->query('//*[@itemprop="dateModified"] | //*[contains(@class, "updated")] | //*[contains(@class, "modified")]');
        if ($updatedElements && $updatedElements->length > 0) {
            $updEl = $updatedElements->item(0);
            $updValue = $updEl->getAttribute('datetime') ?: $updEl->getAttribute('content') ?: trim($updEl->textContent);
            if (!empty($updValue)) {
                $result['hasLastUpdated'] = true;
                $result['lastUpdated'] = $updValue;
            }
        }
    }

    return $result;
}

/**
 * Validate that a page is actually a single product page (not category)
 * Uses the PageClassifier weighted scoring engine
 * Returns true if it appears to be a single product page
 */
function isValidProductPage($html, $dom, $xpath, $url = '') {
    $classifier = new PageClassifier($html, $url);
    $result = $classifier->classify();

    // Return true if classified as product with sufficient confidence
    // Also accept if product score is significantly higher than category score
    if ($result['type'] === 'product') {
        return true;
    }

    // Edge case: if product score is close to threshold and higher than category
    if ($result['scores']['product'] >= 50 &&
        $result['scores']['product'] > $result['scores']['category'] + 20) {
        return true;
    }

    return false;
}

/**
 * Get detailed classification for a page
 * Returns full classification result with scores and signals
 */
function classifyPage($html, $url = '') {
    $classifier = new PageClassifier($html, $url);
    return $classifier->classify();
}

/**
 * Calculate audit score based on findings
 */
function calculateAuditScore($websiteTypes, $discoveredPages, $homepageFactors, $contactPageFactors, $settings, $productPageResults = [], $articlePageResults = []) {
    $score = 100;
    $deductions = [];
    $bonuses = [];
    $severityLevels = $settings['severity_levels'] ?? [
        'critical' => ['points_deduction' => 25],
        'urgent' => ['points_deduction' => 15],
        'moderate' => ['points_deduction' => 10],
        'low' => ['points_deduction' => 5]
    ];

    // Get all required pages for detected types
    $requiredPages = [];
    $requiredPagesConfig = $settings['required_pages'] ?? [];

    foreach ($websiteTypes as $typeKey => $typeData) {
        if (isset($requiredPagesConfig[$typeKey])) {
            foreach ($requiredPagesConfig[$typeKey] as $pageKey => $pageConfig) {
                if ($pageConfig['required'] ?? true) {
                    if (!isset($requiredPages[$pageKey])) {
                        $requiredPages[$pageKey] = $pageConfig;
                    }
                }
            }
        }
    }

    // Deduct for missing required pages
    foreach ($requiredPages as $pageKey => $pageConfig) {
        if (!isset($discoveredPages[$pageKey])) {
            $severity = $pageConfig['severity'] ?? 'moderate';
            $deduction = $severityLevels[$severity]['points_deduction'] ?? 10;
            $score -= $deduction;
            $deductions[] = [
                'type' => 'missing_page',
                'item' => $pageKey,
                'severity' => $severity,
                'deduction' => $deduction
            ];
        }
    }

    // Deduct for missing homepage factors
    foreach ($homepageFactors as $typeKey => $typeData) {
        foreach ($typeData['factors'] ?? [] as $factorKey => $factor) {
            if (!$factor['found']) {
                $severity = $factor['severity'] ?? 'moderate';
                $deduction = $severityLevels[$severity]['points_deduction'] ?? 10;
                $score -= $deduction;
                $deductions[] = [
                    'type' => 'missing_homepage_factor',
                    'websiteType' => $typeKey,
                    'item' => $factor['label'],
                    'severity' => $severity,
                    'deduction' => $deduction
                ];
            }
        }
    }

    // Deduct for missing contact page factors
    if ($contactPageFactors && isset($contactPageFactors['factors'])) {
        foreach ($contactPageFactors['factors'] as $factorKey => $factor) {
            if (!$factor['found']) {
                $severity = $factor['severity'] ?? 'moderate';
                $deduction = $severityLevels[$severity]['points_deduction'] ?? 10;
                $score -= $deduction;
                $deductions[] = [
                    'type' => 'missing_contact_factor',
                    'item' => $factor['label'],
                    'severity' => $severity,
                    'deduction' => $deduction
                ];
            }
        }
    }

    // Score product pages (average of all analyzed product pages)
    if (!empty($productPageResults)) {
        $productIssues = [];
        $productIssueCount = 0;

        foreach ($productPageResults as $productResult) {
            if (isset($productResult['factors'])) {
                foreach ($productResult['factors'] as $factorKey => $factor) {
                    if (!$factor['found']) {
                        $productIssueCount++;
                        $productIssues[$factorKey] = ($productIssues[$factorKey] ?? 0) + 1;
                    }
                }
            }
        }

        // Deduct based on common issues across product pages
        $numProducts = count($productPageResults);
        foreach ($productIssues as $factorKey => $count) {
            // If more than half of products have the issue, it's a pattern
            if ($count >= ceil($numProducts / 2)) {
                // Get factor config from settings
                $factorConfig = $settings['homepage_factors']['ecommerce_product_page'][$factorKey] ?? null;
                if ($factorConfig) {
                    $severity = $factorConfig['severity'] ?? 'moderate';
                    $deduction = $severityLevels[$severity]['points_deduction'] ?? 10;
                    $score -= $deduction;
                    $deductions[] = [
                        'type' => 'missing_product_factor',
                        'item' => $factorConfig['label'] ?? $factorKey,
                        'severity' => $severity,
                        'deduction' => $deduction,
                        'affectedProducts' => $count . '/' . $numProducts
                    ];
                }
            }
        }
    }

    // Score article pages (average of all analyzed article pages)
    if (!empty($articlePageResults)) {
        $articleIssues = [];
        $articleIssueCount = 0;

        foreach ($articlePageResults as $articleResult) {
            if (isset($articleResult['factors'])) {
                foreach ($articleResult['factors'] as $factorKey => $factor) {
                    if (!$factor['found']) {
                        $articleIssueCount++;
                        $articleIssues[$factorKey] = ($articleIssues[$factorKey] ?? 0) + 1;
                    }
                }
            }
        }

        // Deduct based on common issues across article pages
        $numArticles = count($articlePageResults);
        foreach ($articleIssues as $factorKey => $count) {
            // If more than half of articles have the issue, it's a pattern
            if ($count >= ceil($numArticles / 2)) {
                // Get factor config from settings
                $factorConfig = $settings['homepage_factors']['blog_content_article_page'][$factorKey] ?? null;
                if ($factorConfig) {
                    $severity = $factorConfig['severity'] ?? 'moderate';
                    $deduction = $severityLevels[$severity]['points_deduction'] ?? 10;
                    $score -= $deduction;
                    $deductions[] = [
                        'type' => 'missing_article_factor',
                        'item' => $factorConfig['label'] ?? $factorKey,
                        'severity' => $severity,
                        'deduction' => $deduction,
                        'affectedArticles' => $count . '/' . $numArticles
                    ];
                }
            }
        }
    }

    // Ensure score doesn't go below 0
    $score = max(0, $score);

    return [
        'score' => $score,
        'deductions' => $deductions,
        'bonuses' => $bonuses,
        'totalDeductions' => 100 - $score
    ];
}

/**
 * Generate audit summary and recommendations
 */
function generateAuditSummary($auditResults, $settings) {
    $recommendations = [];
    $severityOrder = ['critical', 'urgent', 'moderate', 'low'];

    // Collect all issues
    $issues = [];

    // Missing pages
    $requiredPages = [];
    foreach ($auditResults['websiteTypes'] as $typeKey => $typeData) {
        $typePages = $settings['required_pages'][$typeKey] ?? [];
        foreach ($typePages as $pageKey => $pageConfig) {
            if ($pageConfig['required'] ?? true) {
                $requiredPages[$pageKey] = $pageConfig;
            }
        }
    }

    foreach ($requiredPages as $pageKey => $pageConfig) {
        if (!isset($auditResults['discoveredPages'][$pageKey])) {
            $issues[] = [
                'type' => 'missing_page',
                'severity' => $pageConfig['severity'],
                'message' => "Add a " . ucwords(str_replace('_', ' ', $pageKey)) . " page"
            ];
        }
    }

    // Missing homepage factors
    foreach ($auditResults['homepageFactors'] as $typeKey => $typeData) {
        foreach ($typeData['factors'] ?? [] as $factorKey => $factor) {
            if (!$factor['found']) {
                $issues[] = [
                    'type' => 'missing_factor',
                    'severity' => $factor['severity'],
                    'message' => "Add " . $factor['label'] . " to homepage"
                ];
            }
        }
    }

    // Missing contact page factors
    if (isset($auditResults['contactPageFactors']['factors'])) {
        foreach ($auditResults['contactPageFactors']['factors'] as $factorKey => $factor) {
            if (!$factor['found']) {
                $issues[] = [
                    'type' => 'missing_contact_factor',
                    'severity' => $factor['severity'],
                    'message' => "Add " . $factor['label'] . " to contact page"
                ];
            }
        }
    }

    // Product page issues (aggregate common issues)
    if (!empty($auditResults['productPageResults'])) {
        $productIssues = [];
        $numProducts = count($auditResults['productPageResults']);

        foreach ($auditResults['productPageResults'] as $productResult) {
            if (isset($productResult['factors'])) {
                foreach ($productResult['factors'] as $factorKey => $factor) {
                    if (!$factor['found']) {
                        if (!isset($productIssues[$factorKey])) {
                            $productIssues[$factorKey] = [
                                'label' => $factor['label'],
                                'severity' => $factor['severity'],
                                'count' => 0
                            ];
                        }
                        $productIssues[$factorKey]['count']++;
                    }
                }
            }
        }

        // Add issues for factors missing on most product pages
        foreach ($productIssues as $factorKey => $issue) {
            if ($issue['count'] >= ceil($numProducts / 2)) {
                $issues[] = [
                    'type' => 'missing_product_factor',
                    'severity' => $issue['severity'],
                    'message' => "Add " . $issue['label'] . " to product pages (" . $issue['count'] . "/" . $numProducts . " pages affected)"
                ];
            }
        }
    }

    // Article page issues (aggregate common issues)
    if (!empty($auditResults['articlePageResults'])) {
        $articleIssues = [];
        $numArticles = count($auditResults['articlePageResults']);

        foreach ($auditResults['articlePageResults'] as $articleResult) {
            if (isset($articleResult['factors'])) {
                foreach ($articleResult['factors'] as $factorKey => $factor) {
                    if (!$factor['found']) {
                        if (!isset($articleIssues[$factorKey])) {
                            $articleIssues[$factorKey] = [
                                'label' => $factor['label'],
                                'severity' => $factor['severity'],
                                'count' => 0
                            ];
                        }
                        $articleIssues[$factorKey]['count']++;
                    }
                }
            }
        }

        // Add issues for factors missing on most article pages
        foreach ($articleIssues as $factorKey => $issue) {
            if ($issue['count'] >= ceil($numArticles / 2)) {
                $issues[] = [
                    'type' => 'missing_article_factor',
                    'severity' => $issue['severity'],
                    'message' => "Add " . $issue['label'] . " to article pages (" . $issue['count'] . "/" . $numArticles . " pages affected)"
                ];
            }
        }
    }

    // Sort by severity
    usort($issues, function($a, $b) use ($severityOrder) {
        $aIndex = array_search($a['severity'], $severityOrder);
        $bIndex = array_search($b['severity'], $severityOrder);
        return $aIndex - $bIndex;
    });

    // Generate recommendations
    foreach ($issues as $issue) {
        $recommendations[] = [
            'severity' => $issue['severity'],
            'message' => $issue['message']
        ];
    }

    return [
        'totalIssues' => count($issues),
        'criticalCount' => count(array_filter($issues, fn($i) => $i['severity'] === 'critical')),
        'urgentCount' => count(array_filter($issues, fn($i) => $i['severity'] === 'urgent')),
        'moderateCount' => count(array_filter($issues, fn($i) => $i['severity'] === 'moderate')),
        'lowCount' => count(array_filter($issues, fn($i) => $i['severity'] === 'low')),
        'recommendations' => $recommendations
    ];
}

// Main request handler
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'POST request required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? '';

$settings = loadAuditSettings();
if (!$settings) {
    echo json_encode(['error' => 'Failed to load settings']);
    exit;
}

switch ($action) {
    case 'detect_types':
        // Step 1: Detect website types from homepage
        $url = $input['url'] ?? '';
        if (empty($url)) {
            echo json_encode(['error' => 'URL is required']);
            exit;
        }

        // Add protocol if missing
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . $url;
        }

        // Fetch homepage
        $fetchResult = fetchUrlSafe($url);
        if (!$fetchResult['success']) {
            echo json_encode(['error' => 'Failed to fetch URL: ' . ($fetchResult['error'] ?? 'Unknown error')]);
            exit;
        }

        $html = $fetchResult['html'];

        // Parse HTML - use same approach as crawl.php for consistent detection
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);

        // Detect website types
        $detectedTypes = detectWebsiteTypes($dom, $xpath, $url, $html, $settings);

        echo json_encode([
            'success' => true,
            'url' => $url,
            'detectedTypes' => $detectedTypes,
            'allTypes' => array_map(function($type) {
                return [
                    'label' => $type['label'],
                    'description' => $type['description'],
                    'enabled' => $type['enabled']
                ];
            }, $settings['website_types'])
        ]);
        break;

    case 'run_audit':
        // Step 2: Run full audit with confirmed types
        $url = $input['url'] ?? '';
        $confirmedTypes = $input['confirmedTypes'] ?? [];

        if (empty($url)) {
            echo json_encode(['error' => 'URL is required']);
            exit;
        }

        if (empty($confirmedTypes)) {
            echo json_encode(['error' => 'At least one website type must be selected']);
            exit;
        }

        // Add protocol if missing
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . $url;
        }

        // Fetch homepage
        $fetchResult = fetchUrlSafe($url);
        if (!$fetchResult['success']) {
            echo json_encode(['error' => 'Failed to fetch URL: ' . ($fetchResult['error'] ?? 'Unknown error')]);
            exit;
        }

        $html = $fetchResult['html'];

        // Parse HTML - use same approach as crawl.php for consistent detection
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);

        // Build website types object from confirmed types
        $websiteTypes = [];
        foreach ($confirmedTypes as $typeKey) {
            if (isset($settings['website_types'][$typeKey])) {
                $websiteTypes[$typeKey] = $settings['website_types'][$typeKey];
            }
        }

        // Discover required pages
        $discoveredPages = discoverRequiredPages($dom, $xpath, $url, $websiteTypes, $settings);

        // Detect homepage factors
        $homepageFactors = detectHomepageFactors($dom, $xpath, $html, $websiteTypes, $settings);

        // Analyze contact page if found (for both local_business and ecommerce)
        $contactPageFactors = null;
        if (isset($discoveredPages['contact_us'])) {
            // Determine which website type to use for contact page analysis
            $contactWebsiteType = 'local_business';
            if (in_array('ecommerce', $confirmedTypes)) {
                $contactWebsiteType = 'ecommerce';
            }
            if (in_array('local_business', $confirmedTypes)) {
                $contactWebsiteType = 'local_business'; // Local business takes priority
            }

            // Add small delay to avoid hammering the server
            usleep(500000); // 500ms delay
            $contactPageFactors = analyzeDiscoveredPage(
                $discoveredPages['contact_us']['url'],
                'contact_us',
                $settings,
                $contactWebsiteType
            );
        }

        // Discover and analyze product pages for e-commerce sites
        // NEW APPROACH: Fetch pages first, then use PageClassifier to determine page type
        $productPageResults = [];
        if (in_array('ecommerce', $confirmedTypes)) {
            $validProductCount = 0;
            $productAnalysisDebug = [];
            $processedUrls = []; // Track URLs we've already processed (fetched)
            $addedProductUrls = []; // Track normalized URLs already added (prevent duplicates)
            $addedProductTitles = []; // Track normalized titles already added (catch variants)
            $categoriesToCrawl = []; // Category pages to extract more candidates from
            $categoryCrawlDebug = []; // Debug: track what happens when we crawl categories
            $fromSitemap = false;
            $maxCrawlDepth = 2; // How deep to crawl into categories
            $currentDepth = 0;
            $initialCandidatesCount = 0; // For debugging

            // Step 1: Get initial candidates from homepage
            $candidates = extractCandidateLinks($dom, $xpath, $url, 12);
            $homepageHtml = $html; // Track which HTML we're using

            // Also try regex extraction on homepage (catches JS-rendered links)
            // Check for various product URL patterns
            $hasProductLinksOnHome = strpos($html, '/products/') !== false ||
                                     strpos($html, '/product/') !== false ||
                                     strpos($html, '"handle"') !== false ||
                                     strpos($html, '\\/products\\/') !== false ||
                                     strpos($html, '"/s/') !== false ||
                                     strpos($html, '/foods/') !== false;
            if ($hasProductLinksOnHome) {
                $regexHomeCandidates = extractProductLinksViaRegex($html, $url, 20);
                foreach ($regexHomeCandidates as $rc) {
                    // Add to front of candidates (high priority)
                    array_unshift($candidates, $rc);
                }
                // Remove duplicates while preserving order
                $seenUrls = [];
                $uniqueCandidates = [];
                foreach ($candidates as $c) {
                    if (!isset($seenUrls[$c['url']])) {
                        $seenUrls[$c['url']] = true;
                        $uniqueCandidates[] = $c;
                    }
                }
                $candidates = $uniqueCandidates;
            }

            // If no candidates found and ScrapingBee is available, try JS-rendered fetch of homepage
            // This helps with heavily JS-rendered sites like Goldbelly, Revolve, etc.
            $usedScrapingBeeOnHomepage = false;
            if (empty($candidates) && isScrapingBeeAvailable()) {
                $scrapingBeeResult = fetchUrlWithScrapingBee($url, true);
                if ($scrapingBeeResult['success'] && isset($scrapingBeeResult['source']) && $scrapingBeeResult['source'] === 'scrapingbee') {
                    $usedScrapingBeeOnHomepage = true;
                    $homepageHtml = $scrapingBeeResult['html'];

                    // Use product links extracted by ScrapingBee
                    if (!empty($scrapingBeeResult['productLinks'])) {
                        foreach ($scrapingBeeResult['productLinks'] as $pl) {
                            $candidates[] = [
                                'url' => $pl['href'],
                                'title' => '',
                                'source' => 'scrapingbee'
                            ];
                        }
                    }

                    // Also try regex on ScrapingBee-rendered HTML
                    $sbRegexCandidates = extractProductLinksViaRegex($homepageHtml, $url, 20);
                    foreach ($sbRegexCandidates as $rc) {
                        $rc['source'] = 'scrapingbee_regex';
                        $candidates[] = $rc;
                    }

                    // Remove duplicates
                    $seenUrls = [];
                    $uniqueCandidates = [];
                    foreach ($candidates as $c) {
                        if (!isset($seenUrls[$c['url']])) {
                            $seenUrls[$c['url']] = true;
                            $uniqueCandidates[] = $c;
                        }
                    }
                    $candidates = $uniqueCandidates;
                }
            }

            $initialCandidatesCount = count($candidates);

            // Debug: Store initial candidates info
            $initialCandidatesDebug = array_map(function($c) {
                return ['url' => $c['url'], 'title' => $c['title']];
            }, array_slice($candidates, 0, 10));

            // Step 2: Process candidates - fetch each one and classify it
            // Keep processing until we have 3 products or run out of things to check
            $maxTotalFetches = 30; // Safety limit to avoid infinite loops
            $totalFetches = 0;

            while ($validProductCount < 3 && $totalFetches < $maxTotalFetches) {

                // If no candidates left, try to get more from category pages
                if (empty($candidates) && !empty($categoriesToCrawl)) {
                    $categoryToCrawl = array_shift($categoriesToCrawl);
                    $categoryHtml = $categoryToCrawl['html'];

                    $catDom = new DOMDocument();
                    $catDom->preserveWhiteSpace = false;
                    libxml_use_internal_errors(true);
                    @$catDom->loadHTML('<?xml encoding="UTF-8">' . $categoryHtml);
                    libxml_clear_errors();
                    $catXpath = new DOMXPath($catDom);

                    // First try normal extraction
                    $newCandidates = extractCandidateLinks($catDom, $catXpath, $categoryToCrawl['url'], 10);

                    // Debug: track what we found when crawling this category
                    // Check for various product link patterns in HTML
                    $hasProductLinks = strpos($categoryHtml, '/products/') !== false ||
                                       strpos($categoryHtml, '/product/') !== false ||
                                       strpos($categoryHtml, '"handle"') !== false ||
                                       strpos($categoryHtml, '\\/products\\/') !== false ||
                                       strpos($categoryHtml, '"/s/') !== false ||
                                       strpos($categoryHtml, '/foods/') !== false;

                    // ALWAYS try regex extraction on category pages (not just when DOM extraction fails)
                    // This catches JS-rendered product links in JSON/script data
                    $regexCandidates = [];
                    if ($hasProductLinks) {
                        $regexCandidates = extractProductLinksViaRegex($categoryHtml, $categoryToCrawl['url']);
                        // Add regex candidates to the FRONT of the list (prioritize them)
                        foreach (array_reverse($regexCandidates) as $rc) {
                            array_unshift($newCandidates, $rc);
                        }
                    }

                    // Count how many actual product-like candidates we found (not just category links)
                    $productLikeCandidates = 0;
                    foreach ($newCandidates as $nc) {
                        $ncUrl = $nc['url'] ?? '';
                        // Check if it looks like a product URL (has product patterns, not collection/category)
                        if (preg_match('#/products/|/product/|/s/[^/]+$|/dp/|/item/|/p/[^/]+$#i', $ncUrl)) {
                            $productLikeCandidates++;
                        }
                        // Also count Goldbelly-style URLs: /vendor/product (2 segments with hyphens)
                        $ncPath = parse_url($ncUrl, PHP_URL_PATH) ?? '';
                        $segments = array_filter(explode('/', trim($ncPath, '/')));
                        if (count($segments) === 2 &&
                            !preg_match('#^(collections|foods|restaurants|spotlight|corporate)#i', $segments[0]) &&
                            substr_count($ncPath, '-') >= 2) {
                            $productLikeCandidates++;
                        }
                    }

                    // If we found very few product-like candidates and ScrapingBee is available, try JS-rendered fetch
                    // This helps with heavily JS-rendered sites like Goldbelly, Revolve, etc.
                    $usedScrapingBee = false;
                    if ($productLikeCandidates < 3 && isScrapingBeeAvailable()) {
                        $scrapingBeeResult = fetchUrlWithScrapingBee($categoryToCrawl['url'], true);
                        if ($scrapingBeeResult['success'] && isset($scrapingBeeResult['source']) && $scrapingBeeResult['source'] === 'scrapingbee') {
                            $usedScrapingBee = true;
                            $categoryHtml = $scrapingBeeResult['html'];

                            // Use product links extracted by ScrapingBee
                            if (!empty($scrapingBeeResult['productLinks'])) {
                                foreach ($scrapingBeeResult['productLinks'] as $pl) {
                                    $newCandidates[] = [
                                        'url' => $pl['href'],
                                        'title' => '',
                                        'source' => 'scrapingbee'
                                    ];
                                }
                            }

                            // Also try regex on ScrapingBee-rendered HTML
                            $sbRegexCandidates = extractProductLinksViaRegex($categoryHtml, $categoryToCrawl['url']);
                            foreach ($sbRegexCandidates as $rc) {
                                $rc['source'] = 'scrapingbee_regex';
                                $newCandidates[] = $rc;
                            }

                            // Remove duplicates
                            $seenUrls = [];
                            $uniqueCandidates = [];
                            foreach ($newCandidates as $c) {
                                if (!isset($seenUrls[$c['url']])) {
                                    $seenUrls[$c['url']] = true;
                                    $uniqueCandidates[] = $c;
                                }
                            }
                            $newCandidates = $uniqueCandidates;
                        }
                    }

                    $categoryCrawlDebug[] = [
                        'categoryUrl' => $categoryToCrawl['url'],
                        'candidatesFoundRaw' => count($newCandidates),
                        'productLikeCandidates' => $productLikeCandidates,
                        'regexCandidatesFound' => count($regexCandidates),
                        'htmlHasProductLinks' => $hasProductLinks,
                        'htmlLength' => strlen($categoryHtml),
                        'usedScrapingBee' => $usedScrapingBee,
                        'sampleUrls' => array_slice(array_map(function($c) { return $c['url']; }, $newCandidates), 0, 5)
                    ];

                    // Filter out already processed URLs
                    $addedCount = 0;
                    foreach ($newCandidates as $nc) {
                        if (!isset($processedUrls[$nc['url']])) {
                            $candidates[] = $nc;
                            $addedCount++;
                        }
                    }
                    // Update debug with filtered count
                    $categoryCrawlDebug[count($categoryCrawlDebug) - 1]['candidatesAddedAfterFilter'] = $addedCount;
                }

                // If still no candidates, we're done
                if (empty($candidates)) {
                    break;
                }

                // Process one candidate at a time
                $candidate = array_shift($candidates);
                if (isset($processedUrls[$candidate['url']])) continue;
                $processedUrls[$candidate['url']] = true;
                $totalFetches++;

                sleep(1); // 1 second delay - respect rate limits

                // Fetch the page
                $fetchResult = fetchUrlSafe($candidate['url']);
                if (!$fetchResult['success']) {
                    $productAnalysisDebug[] = [
                        'url' => $candidate['url'],
                        'success' => false,
                        'error' => 'fetch_failed',
                        'pageType' => null
                    ];
                    continue;
                }

                // Use PageClassifier to determine what type of page this is
                $classifier = new PageClassifier($fetchResult['html'], $candidate['url']);
                $classification = $classifier->classify();
                $pageType = $classification['type'] ?? 'other';
                $confidence = $classification['confidence'] ?? 0;

                $productAnalysisDebug[] = [
                    'url' => $candidate['url'],
                    'success' => true,
                    'pageType' => $pageType,
                    'confidence' => $confidence,
                    'scores' => $classification['scores'] ?? []
                ];

                if ($pageType === 'product' && $confidence >= 50) {
                    // Extract actual product title from the page HTML
                    $productTitle = extractProductTitle($fetchResult['html'], $candidate['title']);

                    // Skip gift cards, warranties, subscriptions etc.
                    if (shouldSkipProduct($productTitle, $candidate['url'])) {
                        continue;
                    }

                    // Double-check: if the title looks like a category page, skip it
                    if (looksLikeCategoryTitle($productTitle)) {
                        // Actually a category page that was misclassified
                        if (count($categoriesToCrawl) < 5) {
                            $categoriesToCrawl[] = [
                                'url' => $candidate['url'],
                                'html' => $fetchResult['html'],
                                'title' => $candidate['title']
                            ];
                        }
                        continue;
                    }

                    // This is a product page - analyze it fully
                    $productAnalysis = analyzeDiscoveredPage(
                        $candidate['url'],
                        'product',
                        $settings,
                        'ecommerce',
                        $fetchResult['html'] // Pass the already-fetched HTML
                    );

                    if (isset($productAnalysis['success']) && $productAnalysis['success']) {
                        // Check for duplicates using both normalized URL and normalized title
                        // This catches product variants (same product with different color/size params)
                        $normalizedUrl = normalizeProductUrl($candidate['url']);
                        $normalizedTitle = normalizeProductTitle($productTitle);

                        $isDuplicate = isset($addedProductUrls[$normalizedUrl]) ||
                                       isset($addedProductTitles[$normalizedTitle]);

                        if (!$isDuplicate) {
                            $productAnalysis['title'] = $productTitle;
                            $productAnalysis['classifierConfidence'] = $confidence;
                            $productPageResults[] = $productAnalysis;
                            $addedProductUrls[$normalizedUrl] = true;
                            $addedProductTitles[$normalizedTitle] = true;
                            $validProductCount++;
                        }
                    }
                } elseif ($pageType === 'category') {
                    // This is a category page
                    // If we haven't found any products yet and ScrapingBee is available,
                    // immediately try to get products from this category via JS rendering
                    if ($validProductCount === 0 && isScrapingBeeAvailable() && count($categoriesToCrawl) < 2) {
                        $scrapingBeeResult = fetchUrlWithScrapingBee($candidate['url'], true);
                        if ($scrapingBeeResult['success'] && !empty($scrapingBeeResult['productLinks'])) {
                            // Add ScrapingBee-found products to the front of candidates
                            foreach ($scrapingBeeResult['productLinks'] as $pl) {
                                $productUrl = $pl['href'];
                                if (!isset($processedUrls[$productUrl])) {
                                    array_unshift($candidates, [
                                        'url' => $productUrl,
                                        'title' => '',
                                        'source' => 'scrapingbee_category'
                                    ]);
                                }
                            }
                            // Also try regex on ScrapingBee HTML
                            $sbCandidates = extractProductLinksViaRegex($scrapingBeeResult['html'], $candidate['url']);
                            foreach ($sbCandidates as $sbc) {
                                if (!isset($processedUrls[$sbc['url']])) {
                                    $sbc['source'] = 'scrapingbee_regex';
                                    array_unshift($candidates, $sbc);
                                }
                            }
                            // Remove duplicates
                            $seenUrls = [];
                            $uniqueCandidates = [];
                            foreach ($candidates as $c) {
                                if (!isset($seenUrls[$c['url']])) {
                                    $seenUrls[$c['url']] = true;
                                    $uniqueCandidates[] = $c;
                                }
                            }
                            $candidates = $uniqueCandidates;

                            $categoryCrawlDebug[] = [
                                'categoryUrl' => $candidate['url'],
                                'usedScrapingBee' => true,
                                'productsFound' => count($scrapingBeeResult['productLinks']),
                                'source' => 'immediate_category_crawl'
                            ];
                        }
                    }

                    // Also add to queue for later crawling if needed
                    if (count($categoriesToCrawl) < 5) {
                        $categoriesToCrawl[] = [
                            'url' => $candidate['url'],
                            'html' => $fetchResult['html'],
                            'title' => $candidate['title']
                        ];
                    }
                }
            }

            // Step 3: If still no products, try shop page
            if ($validProductCount < 3) {
                $shopPageUrl = findShopPageUrl($xpath, $url);
                if ($shopPageUrl && !isset($processedUrls[$shopPageUrl])) {
                    sleep(1);
                    $shopFetchResult = fetchUrlSafe($shopPageUrl);
                    if ($shopFetchResult['success']) {
                        $shopDom = new DOMDocument();
                        $shopDom->preserveWhiteSpace = false;
                        libxml_use_internal_errors(true);
                        @$shopDom->loadHTML('<?xml encoding="UTF-8">' . $shopFetchResult['html']);
                        libxml_clear_errors();
                        $shopXpath = new DOMXPath($shopDom);

                        $shopCandidates = extractCandidateLinks($shopDom, $shopXpath, $shopPageUrl, 10);

                        foreach ($shopCandidates as $candidate) {
                            if ($validProductCount >= 3) break;
                            if (isset($processedUrls[$candidate['url']])) continue;
                            $processedUrls[$candidate['url']] = true;

                            sleep(1);
                            $fetchResult = fetchUrlSafe($candidate['url']);
                            if (!$fetchResult['success']) continue;

                            $classifier = new PageClassifier($fetchResult['html'], $candidate['url']);
                            $classification = $classifier->classify();

                            if (($classification['type'] ?? '') === 'product' && ($classification['confidence'] ?? 0) >= 50) {
                                $productTitle = extractProductTitle($fetchResult['html'], $candidate['title']);

                                // Skip gift cards, warranties, subscriptions etc.
                                if (shouldSkipProduct($productTitle, $candidate['url'])) {
                                    continue;
                                }

                                // Skip if title looks like a category
                                if (looksLikeCategoryTitle($productTitle)) {
                                    continue;
                                }

                                $productAnalysis = analyzeDiscoveredPage(
                                    $candidate['url'],
                                    'product',
                                    $settings,
                                    'ecommerce',
                                    $fetchResult['html']
                                );

                                if (isset($productAnalysis['success']) && $productAnalysis['success']) {
                                    // Check for duplicates using normalized URL and title
                                    $normalizedUrl = normalizeProductUrl($candidate['url']);
                                    $normalizedTitle = normalizeProductTitle($productTitle);

                                    $isDuplicate = isset($addedProductUrls[$normalizedUrl]) ||
                                                   isset($addedProductTitles[$normalizedTitle]);

                                    if (!$isDuplicate) {
                                        $productAnalysis['title'] = $productTitle;
                                        $productPageResults[] = $productAnalysis;
                                        $addedProductUrls[$normalizedUrl] = true;
                                        $addedProductTitles[$normalizedTitle] = true;
                                        $validProductCount++;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Step 4: Last resort - try XML sitemap
            if ($validProductCount < 3) {
                $sitemapCandidates = discoverProductsFromSitemap($url, 6);
                $fromSitemap = true;

                foreach ($sitemapCandidates as $candidate) {
                    if ($validProductCount >= 3) break;
                    if (isset($processedUrls[$candidate['url']])) continue;
                    $processedUrls[$candidate['url']] = true;

                    sleep(1);
                    // Fetch the page first so we can extract proper title
                    $fetchResult = fetchUrlSafe($candidate['url']);
                    if (!$fetchResult['success']) continue;

                    $productTitle = extractProductTitle($fetchResult['html'], $candidate['title']);

                    // Skip gift cards, warranties, subscriptions etc.
                    if (shouldSkipProduct($productTitle, $candidate['url'])) {
                        continue;
                    }

                    // Skip if title looks like a category
                    if (looksLikeCategoryTitle($productTitle)) {
                        continue;
                    }

                    $productAnalysis = analyzeDiscoveredPage(
                        $candidate['url'],
                        'product',
                        $settings,
                        'ecommerce',
                        $fetchResult['html']
                    );

                    if (isset($productAnalysis['success']) && $productAnalysis['success']) {
                        // Check for duplicates using normalized URL and title
                        $normalizedUrl = normalizeProductUrl($candidate['url']);
                        $normalizedTitle = normalizeProductTitle($productTitle);

                        $isDuplicate = isset($addedProductUrls[$normalizedUrl]) ||
                                       isset($addedProductTitles[$normalizedTitle]);

                        if (!$isDuplicate) {
                            $productAnalysis['title'] = $productTitle;
                            $productPageResults[] = $productAnalysis;
                            $addedProductUrls[$normalizedUrl] = true;
                            $addedProductTitles[$normalizedTitle] = true;
                            $validProductCount++;
                        }
                    }
                }
            }
        }

        // Discover and analyze article pages for blog/content sites
        // Uses fetch-then-classify approach with PageClassifier (same as products)
        $articlePageResults = [];
        if (in_array('blog_content', $confirmedTypes)) {
            // Step 1: Find a blog/articles listing page
            $blogPageUrl = findBlogPageUrl($xpath, $url);

            // Step 2: If we found a blog page, fetch it and extract candidate links
            $articleCandidates = [];
            $processedArticleUrls = [];

            if ($blogPageUrl && $blogPageUrl !== $url) {
                sleep(1);
                $blogFetchResult = fetchUrlSafe($blogPageUrl);
                if ($blogFetchResult['success']) {
                    $blogDom = new DOMDocument();
                    $blogDom->preserveWhiteSpace = false;
                    libxml_use_internal_errors(true);
                    @$blogDom->loadHTML('<?xml encoding="UTF-8">' . $blogFetchResult['html']);
                    libxml_clear_errors();
                    $blogXpath = new DOMXPath($blogDom);

                    $articleCandidates = extractArticleCandidateLinks($blogDom, $blogXpath, $blogPageUrl, 12);
                }
            }

            // Also extract from homepage if blog page didn't give enough
            if (count($articleCandidates) < 6) {
                $homepageCandidates = extractArticleCandidateLinks($dom, $xpath, $url, 12);
                foreach ($homepageCandidates as $candidate) {
                    if (!isset($processedArticleUrls[$candidate['url']])) {
                        $articleCandidates[] = $candidate;
                        $processedArticleUrls[$candidate['url']] = true;
                    }
                }
            }

            // Fallback to old method if we don't have candidates
            if (empty($articleCandidates)) {
                $articleCandidates = discoverArticlePages($dom, $xpath, $url, 6);
            }

            $validArticleCount = 0;
            $addedArticleUrls = []; // Track URLs already added to results (prevent duplicates)

            // Step 3: Fetch and classify each candidate
            foreach ($articleCandidates as $candidate) {
                if ($validArticleCount >= 3) break;

                // Skip duplicates
                if (isset($addedArticleUrls[$candidate['url']])) {
                    continue;
                }

                sleep(1); // 1 second delay - respect rate limits

                // Fetch the page first
                $fetchResult = fetchUrlSafe($candidate['url']);
                if (!$fetchResult['success']) continue;

                // Use PageClassifier to verify it's an article page
                $classifier = new PageClassifier($fetchResult['html'], $candidate['url']);
                $classification = $classifier->classify();

                // Skip if not classified as article (must be confident)
                if ($classification['type'] !== 'article' || $classification['confidence'] < 0.5) {
                    continue;
                }

                // Extract proper title from page content
                $articleTitle = extractArticleTitle($fetchResult['html'], $candidate['title']);

                // Skip if title looks like a category/archive
                if (looksLikeBlogCategoryTitle($articleTitle)) {
                    continue;
                }

                // Now analyze the page for audit factors
                $articleAnalysis = analyzeDiscoveredPage(
                    $candidate['url'],
                    'article',
                    $settings,
                    'blog_content',
                    $fetchResult['html']
                );

                // Skip failed analysis
                if (!isset($articleAnalysis['success']) || !$articleAnalysis['success']) {
                    continue;
                }

                // Check for duplicates before adding
                if (!isset($addedArticleUrls[$candidate['url']])) {
                    $articleAnalysis['title'] = $articleTitle;
                    $articlePageResults[] = $articleAnalysis;
                    $addedArticleUrls[$candidate['url']] = true;
                    $validArticleCount++;
                }
            }
        }

        // Calculate audit score
        $scoreResult = calculateAuditScore(
            $websiteTypes,
            $discoveredPages,
            $homepageFactors,
            $contactPageFactors,
            $settings,
            $productPageResults,
            $articlePageResults
        );

        // Build full audit results
        $auditResults = [
            'url' => $url,
            'websiteTypes' => $websiteTypes,
            'discoveredPages' => $discoveredPages,
            'homepageFactors' => $homepageFactors,
            'contactPageFactors' => $contactPageFactors,
            'productPageResults' => $productPageResults,
            'articlePageResults' => $articlePageResults,
            'score' => $scoreResult,
            '_debug' => [
                'initialCandidatesCount' => isset($initialCandidatesCount) ? $initialCandidatesCount : 0,
                'initialCandidates' => isset($initialCandidatesDebug) ? $initialCandidatesDebug : [],
                'fromSitemap' => isset($fromSitemap) ? $fromSitemap : false,
                'usedScrapingBeeOnHomepage' => isset($usedScrapingBeeOnHomepage) ? $usedScrapingBeeOnHomepage : false,
                'scrapingBeeAvailable' => isScrapingBeeAvailable(),
                'productAnalysisResults' => isset($productAnalysisDebug) ? $productAnalysisDebug : [],
                'categoryCrawlDebug' => isset($categoryCrawlDebug) ? $categoryCrawlDebug : [],
                'categoriesToCrawlCount' => isset($categoriesToCrawl) ? count($categoriesToCrawl) : 0,
                'processedUrlsCount' => isset($processedUrls) ? count($processedUrls) : 0
            ]
        ];

        // Generate summary
        $summary = generateAuditSummary($auditResults, $settings);

        echo json_encode([
            'success' => true,
            'audit' => $auditResults,
            'summary' => $summary,
            'severityLevels' => $settings['severity_levels']
        ]);
        break;

    case 'discover_pages':
        // Standalone page discovery (for debugging/testing)
        $url = $input['url'] ?? '';
        $types = $input['types'] ?? [];

        if (empty($url)) {
            echo json_encode(['error' => 'URL is required']);
            exit;
        }

        // Add protocol if missing
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . $url;
        }

        // Fetch homepage
        $fetchResult = fetchUrlSafe($url);
        if (!$fetchResult['success']) {
            echo json_encode(['error' => 'Failed to fetch URL']);
            exit;
        }

        $html = $fetchResult['html'];

        // Parse HTML - use same approach as crawl.php for consistent detection
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);

        $websiteTypes = [];
        foreach ($types as $typeKey) {
            if (isset($settings['website_types'][$typeKey])) {
                $websiteTypes[$typeKey] = $settings['website_types'][$typeKey];
            }
        }

        if (empty($websiteTypes)) {
            // Use all types if none specified
            $websiteTypes = $settings['website_types'];
        }

        $discoveredPages = discoverRequiredPages($dom, $xpath, $url, $websiteTypes, $settings);

        echo json_encode([
            'success' => true,
            'url' => $url,
            'discoveredPages' => $discoveredPages
        ]);
        break;

    default:
        echo json_encode(['error' => 'Invalid action. Use: detect_types, run_audit, or discover_pages']);
}
