<?php
// Debug script to see what's actually being fetched and test detection

header('Content-Type: text/html; charset=utf-8');

$url = $_GET['url'] ?? 'https://www.tomsguide.com/tvs/ces-2026-could-change-tvs-forever-heres-what-to-expect';

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 5,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.5',
        'Connection: keep-alive',
    ]
]);

$html = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "<h1>Debug Fetch Results</h1>";
echo "<p><strong>URL:</strong> $url</p>";
echo "<p><strong>HTTP Code:</strong> $httpCode</p>";
echo "<p><strong>HTML Length:</strong> " . strlen($html) . " bytes</p>";

echo "<h2>Schema Detection Tests</h2>";

// Test 1: Check for application/ld+json
echo "<h3>Test 1: application/ld+json in raw HTML</h3>";
if (preg_match('/application\/ld\+json/i', $html)) {
    echo "<p style='color:green'>✓ Found 'application/ld+json' in HTML</p>";

    // Count how many
    preg_match_all('/application\/ld\+json/i', $html, $matches);
    echo "<p>Count: " . count($matches[0]) . " occurrences</p>";
} else {
    echo "<p style='color:red'>✗ NOT found</p>";
}

// Test 2: Try to extract JSON-LD scripts
echo "<h3>Test 2: Extract JSON-LD script tags</h3>";
$pattern1 = '/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is';
if (preg_match_all($pattern1, $html, $matches)) {
    echo "<p style='color:green'>✓ Found " . count($matches[0]) . " JSON-LD scripts with pattern 1</p>";
    foreach ($matches[1] as $i => $content) {
        echo "<details><summary>Script " . ($i+1) . " (first 500 chars)</summary>";
        echo "<pre>" . htmlspecialchars(substr($content, 0, 500)) . "...</pre></details>";
    }
} else {
    echo "<p style='color:orange'>Pattern 1 failed. Trying alternative patterns...</p>";

    // Alternative pattern - more flexible
    $pattern2 = '/<script[^>]*type\s*=\s*["\']?application\/ld\+json["\']?[^>]*>([\s\S]*?)<\/script>/i';
    if (preg_match_all($pattern2, $html, $matches)) {
        echo "<p style='color:green'>✓ Found " . count($matches[0]) . " JSON-LD scripts with pattern 2</p>";
        foreach ($matches[1] as $i => $content) {
            echo "<details><summary>Script " . ($i+1) . " (first 500 chars)</summary>";
            echo "<pre>" . htmlspecialchars(substr($content, 0, 500)) . "...</pre></details>";
        }
    } else {
        echo "<p style='color:red'>✗ Pattern 2 also failed</p>";

        // Let's see what script tags look like
        echo "<h4>Let's look at script tags containing 'ld+json':</h4>";
        if (preg_match_all('/<script[^>]*ld\+json[^>]*>/i', $html, $scriptTags)) {
            echo "<p>Found script tags:</p><pre>" . htmlspecialchars(print_r($scriptTags[0], true)) . "</pre>";
        }
    }
}

// Test 3: Check for datePublished
echo "<h3>Test 3: datePublished in HTML</h3>";
if (preg_match('/datePublished/i', $html)) {
    echo "<p style='color:green'>✓ Found 'datePublished' in HTML</p>";

    // Try to extract it
    if (preg_match('/"datePublished"\s*:\s*"([^"]+)"/i', $html, $matches)) {
        echo "<p>Value: <code>" . htmlspecialchars($matches[1]) . "</code></p>";
    }
} else {
    echo "<p style='color:red'>✗ NOT found</p>";
}

// Test 4: Check for article:published_time
echo "<h3>Test 4: article:published_time meta tag</h3>";
if (preg_match('/article:published_time/i', $html)) {
    echo "<p style='color:green'>✓ Found 'article:published_time' in HTML</p>";

    // Try to extract it
    if (preg_match('/<meta[^>]+property=["\']article:published_time["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $matches)) {
        echo "<p>Value: <code>" . htmlspecialchars($matches[1]) . "</code></p>";
    } else if (preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']article:published_time["\']/i', $html, $matches)) {
        echo "<p>Value (alt order): <code>" . htmlspecialchars($matches[1]) . "</code></p>";
    } else {
        echo "<p style='color:orange'>Found the text but couldn't extract value. Let's see the actual tag:</p>";
        if (preg_match('/<meta[^>]*article:published_time[^>]*>/i', $html, $tagMatch)) {
            echo "<pre>" . htmlspecialchars($tagMatch[0]) . "</pre>";
        }
    }
} else {
    echo "<p style='color:red'>✗ NOT found</p>";
}

// Test 5: Check for any time elements
echo "<h3>Test 5: time elements with datetime</h3>";
if (preg_match_all('/<time[^>]+datetime=["\']([^"\']+)["\']/i', $html, $matches)) {
    echo "<p style='color:green'>✓ Found " . count($matches[0]) . " time elements</p>";
    foreach ($matches[1] as $i => $datetime) {
        if ($i < 5) {
            echo "<p>  - <code>" . htmlspecialchars($datetime) . "</code></p>";
        }
    }
} else {
    echo "<p style='color:red'>✗ NOT found</p>";
}

// Test 6: Check for "days ago" pattern
echo "<h3>Test 6: Relative date patterns ('X days ago')</h3>";
if (preg_match('/(\d+\s+(hour|day|week|month)s?\s+ago)/i', $html, $matches)) {
    echo "<p style='color:green'>✓ Found: <code>" . htmlspecialchars($matches[0]) . "</code></p>";
} else {
    echo "<p style='color:red'>✗ NOT found</p>";
}

// Test 7: Check for time elements
echo "<h3>Test 7: All &lt;time&gt; elements</h3>";
if (preg_match_all('/<time[^>]*>.*?<\/time>/is', $html, $timeMatches)) {
    echo "<p style='color:green'>✓ Found " . count($timeMatches[0]) . " time elements</p>";
    foreach ($timeMatches[0] as $i => $timeEl) {
        if ($i < 5) {
            echo "<pre>" . htmlspecialchars($timeEl) . "</pre>";
        }
    }
} else {
    echo "<p style='color:red'>✗ No time elements found</p>";
}

// Test 8: Check for published/date classes
echo "<h3>Test 8: Elements with date-related classes</h3>";
$dateClassPatterns = [
    'class="[^"]*date[^"]*"',
    'class="[^"]*publish[^"]*"',
    'class="[^"]*posted[^"]*"',
    'class="[^"]*byline[^"]*"',
];
foreach ($dateClassPatterns as $pattern) {
    if (preg_match('/' . $pattern . '/i', $html, $matches)) {
        echo "<p style='color:green'>✓ Found: <code>" . htmlspecialchars($matches[0]) . "</code></p>";
    }
}

// Test 7: Show first 2000 chars of HTML for inspection
echo "<h3>First 3000 chars of HTML (for inspection)</h3>";
echo "<details><summary>Click to expand</summary>";
echo "<pre>" . htmlspecialchars(substr($html, 0, 3000)) . "</pre>";
echo "</details>";

// Test 8: Search for where the schema might be
echo "<h3>Searching for 'ld+json' context</h3>";
$pos = stripos($html, 'ld+json');
if ($pos !== false) {
    $start = max(0, $pos - 100);
    $context = substr($html, $start, 300);
    echo "<pre>" . htmlspecialchars($context) . "</pre>";
}
