<?php
/**
 * Debug: See what links are in Goldbelly HTML
 */
header('Content-Type: text/plain');

require_once 'crawl.php';

$testUrl = 'https://goldbelly.com/collections/best-sellers';

echo "Fetching: $testUrl\n\n";

$result = fetchUrlWithScrapingBee($testUrl, true);

if (!$result['success']) {
    echo "Failed: " . ($result['error'] ?? 'Unknown error') . "\n";
    exit;
}

$html = $result['html'];
echo "Got " . strlen($html) . " bytes of HTML\n\n";

// Find ALL href values (both " and ')
preg_match_all('#href=["\']([^"\']+)["\']#i', $html, $matches);
$allHrefs = array_unique($matches[1]);

echo "=== ALL HREFS (" . count($allHrefs) . " total) ===\n";
foreach ($allHrefs as $href) {
    echo "  $href\n";
}

// Look for Next.js style links or data attributes
echo "\n\n=== NEXT.JS / REACT PATTERNS ===\n";

// Look for data-href or similar
preg_match_all('#data-[a-z-]*href[=:]["\']([^"\']+)["\']#i', $html, $dataHrefs);
echo "data-*href: " . count($dataHrefs[1]) . "\n";
foreach (array_slice(array_unique($dataHrefs[1]), 0, 10) as $h) {
    echo "  $h\n";
}

// Look for JSON data with URLs
echo "\n\n=== JSON DATA WITH URLS ===\n";
preg_match_all('#"(url|href|link|path)":\s*"(/[^"]+)"#i', $html, $jsonUrls);
$uniqueJsonUrls = array_unique($jsonUrls[2]);
echo "Found " . count($uniqueJsonUrls) . " URLs in JSON:\n";
foreach (array_slice($uniqueJsonUrls, 0, 30) as $u) {
    echo "  $u\n";
}

// Look for goldbelly.com URLs
echo "\n\n=== GOLDBELLY.COM URLS IN HTML ===\n";
preg_match_all('#https?://(?:www\.)?goldbelly\.com(/[a-zA-Z0-9/_-]+)#i', $html, $gbUrls);
$uniqueGbUrls = array_unique($gbUrls[1]);
echo "Found " . count($uniqueGbUrls) . " goldbelly.com paths:\n";
foreach (array_slice($uniqueGbUrls, 0, 30) as $u) {
    echo "  $u\n";
}

// Look for product-like slugs in any context
echo "\n\n=== PRODUCT-LIKE SLUGS (vendor/product pattern) ===\n";
preg_match_all('#["\'/]([a-z][-a-z0-9]+/[a-z][-a-z0-9]+-[-a-z0-9]+)["\'\s\?]#i', $html, $slugs);
$uniqueSlugs = array_unique($slugs[1]);
echo "Found " . count($uniqueSlugs) . " potential product slugs:\n";
foreach (array_slice($uniqueSlugs, 0, 30) as $s) {
    echo "  /$s\n";
}

// Look for __NEXT_DATA__ which contains the page data in Next.js apps
echo "\n\n=== NEXT.JS __NEXT_DATA__ ===\n";
if (preg_match('#<script id="__NEXT_DATA__"[^>]*>(.+?)</script>#s', $html, $nextData)) {
    $jsonData = json_decode($nextData[1], true);
    if ($jsonData) {
        echo "Found __NEXT_DATA__ JSON!\n";

        // Look for products in the data
        $jsonStr = $nextData[1];

        // Find product URLs in the JSON
        preg_match_all('#"url"\s*:\s*"(/[^"]+)"#', $jsonStr, $urlsInJson);
        echo "\nURLs in __NEXT_DATA__: " . count($urlsInJson[1]) . "\n";
        foreach (array_unique($urlsInJson[1]) as $u) {
            echo "  $u\n";
        }

        // Look for "slug" fields
        preg_match_all('#"slug"\s*:\s*"([^"]+)"#', $jsonStr, $slugsInJson);
        echo "\nSlugs in __NEXT_DATA__: " . count($slugsInJson[1]) . "\n";
        foreach (array_slice(array_unique($slugsInJson[1]), 0, 30) as $s) {
            echo "  $s\n";
        }

        // Look for product names
        preg_match_all('#"name"\s*:\s*"([^"]{10,80})"#', $jsonStr, $namesInJson);
        echo "\nNames in __NEXT_DATA__: " . count($namesInJson[1]) . "\n";
        foreach (array_slice(array_unique($namesInJson[1]), 0, 20) as $n) {
            echo "  $n\n";
        }
    } else {
        echo "Found __NEXT_DATA__ but couldn't parse JSON\n";
        echo substr($nextData[1], 0, 2000);
    }
} else {
    echo "No __NEXT_DATA__ found\n";
}

// Look for any script tags with product data
echo "\n\n=== SCRIPT TAGS WITH PRODUCT/ITEM DATA ===\n";
preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $scripts);
foreach ($scripts[1] as $script) {
    if (stripos($script, 'product') !== false || stripos($script, 'item') !== false) {
        if (strlen($script) > 100 && strlen($script) < 50000) {
            // Look for product URLs in this script
            preg_match_all('#["\']/([\w-]+/[\w-]+-[\w-]+)["\']#', $script, $prodUrls);
            if (!empty($prodUrls[1])) {
                echo "Found product-like URLs in script:\n";
                foreach (array_slice(array_unique($prodUrls[1]), 0, 20) as $p) {
                    echo "  /$p\n";
                }
            }
        }
    }
}

// Show a sample from later in the HTML (after the CSS)
echo "\n\n=== SAMPLE HTML (chars 50000-55000) ===\n";
echo substr($html, 50000, 5000);
