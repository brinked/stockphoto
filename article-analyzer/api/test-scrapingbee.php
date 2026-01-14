<?php
/**
 * Test ScrapingBee with Goldbelly
 */
header('Content-Type: application/json');

require_once 'crawl.php';

$testUrl = $_GET['url'] ?? 'https://goldbelly.com/collections/best-sellers';

echo "Testing ScrapingBee with: $testUrl\n\n";

if (!isScrapingBeeAvailable()) {
    echo json_encode(['error' => 'ScrapingBee not available']);
    exit;
}

$result = fetchUrlWithScrapingBee($testUrl, true);

echo json_encode([
    'success' => $result['success'] ?? false,
    'source' => $result['source'] ?? 'unknown',
    'error' => $result['error'] ?? null,
    'htmlLength' => strlen($result['html'] ?? ''),
    'productLinksCount' => count($result['productLinks'] ?? []),
    'productLinks' => array_slice($result['productLinks'] ?? [], 0, 10),
    'htmlSample' => substr($result['html'] ?? '', 0, 2000)
], JSON_PRETTY_PRINT);
