<?php
/**
 * Batch URL Auditing API
 * Handles queue management for bulk website auditing
 *
 * Endpoints:
 * - action=add_urls: Add URLs to the queue
 * - action=get_queue: Get current queue status
 * - action=process: Process next batch of URLs
 * - action=get_results: Get results with filtering/search
 * - action=clear_queue: Clear pending queue items
 * - action=clear_results: Clear all results
 * - action=get_stats: Get overall statistics
 * - action=retry_failed: Retry failed URLs
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Database setup
$dbPath = __DIR__ . '/batch_audit.db';
$db = new SQLite3($dbPath);

// Create tables if they don't exist
$db->exec('
    CREATE TABLE IF NOT EXISTS queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        url TEXT NOT NULL,
        status TEXT DEFAULT "pending",
        priority INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        started_at DATETIME,
        completed_at DATETIME,
        error_message TEXT,
        retry_count INTEGER DEFAULT 0
    )
');

$db->exec('
    CREATE TABLE IF NOT EXISTS results (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        queue_id INTEGER,
        url TEXT NOT NULL,
        domain TEXT,
        website_types TEXT,
        is_ecommerce INTEGER DEFAULT 0,
        product_detection_success INTEGER DEFAULT 0,
        products_found INTEGER DEFAULT 0,
        product_urls TEXT,
        sample_product_urls TEXT,
        homepage_score REAL,
        overall_score REAL,
        required_pages_found INTEGER DEFAULT 0,
        required_pages_total INTEGER DEFAULT 0,
        has_contact INTEGER DEFAULT 0,
        has_about INTEGER DEFAULT 0,
        has_privacy INTEGER DEFAULT 0,
        raw_audit_data TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (queue_id) REFERENCES queue(id)
    )
');

// Create indexes for faster searching
$db->exec('CREATE INDEX IF NOT EXISTS idx_queue_status ON queue(status)');
$db->exec('CREATE INDEX IF NOT EXISTS idx_results_domain ON results(domain)');
$db->exec('CREATE INDEX IF NOT EXISTS idx_results_ecommerce ON results(is_ecommerce)');
$db->exec('CREATE INDEX IF NOT EXISTS idx_results_product_success ON results(product_detection_success)');

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'add_urls':
        addUrls();
        break;
    case 'get_queue':
        getQueue();
        break;
    case 'process':
        processQueue();
        break;
    case 'get_results':
        getResults();
        break;
    case 'get_errors':
        getErrors();
        break;
    case 'clear_queue':
        clearQueue();
        break;
    case 'clear_results':
        clearResults();
        break;
    case 'get_stats':
        getStats();
        break;
    case 'retry_failed':
        retryFailed();
        break;
    case 'delete_result':
        deleteResult();
        break;
    case 'export_results':
        exportResults();
        break;
    default:
        echo json_encode(['error' => 'Invalid action']);
}

/**
 * Add multiple URLs to the queue
 */
function addUrls() {
    global $db;

    $input = json_decode(file_get_contents('php://input'), true);
    $urls = $input['urls'] ?? [];

    if (empty($urls)) {
        echo json_encode(['error' => 'No URLs provided']);
        return;
    }

    $added = 0;
    $duplicates = 0;
    $invalid = 0;

    $stmt = $db->prepare('SELECT COUNT(*) FROM queue WHERE url = :url AND status IN ("pending", "processing")');
    $insertStmt = $db->prepare('INSERT INTO queue (url, priority) VALUES (:url, :priority)');

    foreach ($urls as $index => $url) {
        $url = trim($url);

        // Skip empty lines
        if (empty($url)) continue;

        // Normalize URL
        $url = normalizeUrl($url);

        // Validate URL
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $invalid++;
            continue;
        }

        // Check for duplicates in pending/processing queue
        $stmt->bindValue(':url', $url, SQLITE3_TEXT);
        $result = $stmt->execute();
        $count = $result->fetchArray()[0];

        if ($count > 0) {
            $duplicates++;
            continue;
        }

        // Add to queue with priority (earlier URLs get higher priority)
        $insertStmt->bindValue(':url', $url, SQLITE3_TEXT);
        $insertStmt->bindValue(':priority', 1000 - $index, SQLITE3_INTEGER);
        $insertStmt->execute();
        $added++;
    }

    echo json_encode([
        'success' => true,
        'added' => $added,
        'duplicates' => $duplicates,
        'invalid' => $invalid,
        'total_pending' => getQueueCount('pending')
    ]);
}

/**
 * Get current queue status
 */
function getQueue() {
    global $db;

    $limit = intval($_GET['limit'] ?? 100);
    $offset = intval($_GET['offset'] ?? 0);
    $status = $_GET['status'] ?? null;

    $where = '';
    if ($status) {
        $where = "WHERE status = '" . $db->escapeString($status) . "'";
    }

    $result = $db->query("
        SELECT * FROM queue
        $where
        ORDER BY
            CASE status
                WHEN 'processing' THEN 0
                WHEN 'pending' THEN 1
                WHEN 'completed' THEN 2
                WHEN 'failed' THEN 3
            END,
            priority DESC,
            created_at ASC
        LIMIT $limit OFFSET $offset
    ");

    $items = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $items[] = $row;
    }

    echo json_encode([
        'items' => $items,
        'counts' => [
            'pending' => getQueueCount('pending'),
            'processing' => getQueueCount('processing'),
            'completed' => getQueueCount('completed'),
            'failed' => getQueueCount('failed'),
            'total' => getQueueCount()
        ]
    ]);
}

/**
 * Process the next batch of URLs
 */
function processQueue() {
    global $db;

    $input = json_decode(file_get_contents('php://input'), true);
    $batchSize = min(intval($input['batch_size'] ?? 1), 5); // Max 5 at a time
    $maxRetries = intval($input['max_retries'] ?? 3);

    // Check if there are any currently processing (safety check)
    $processingCount = getQueueCount('processing');
    if ($processingCount >= $batchSize) {
        echo json_encode([
            'status' => 'busy',
            'message' => "Already processing $processingCount URLs",
            'processing' => $processingCount
        ]);
        return;
    }

    // Get next pending URLs
    $toProcess = $batchSize - $processingCount;
    $result = $db->query("
        SELECT * FROM queue
        WHERE status = 'pending'
        ORDER BY priority DESC, created_at ASC
        LIMIT $toProcess
    ");

    $urls = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $urls[] = $row;
    }

    if (empty($urls)) {
        echo json_encode([
            'status' => 'empty',
            'message' => 'No pending URLs in queue'
        ]);
        return;
    }

    // Mark as processing
    $ids = array_column($urls, 'id');
    $idList = implode(',', $ids);
    $db->exec("UPDATE queue SET status = 'processing', started_at = datetime('now') WHERE id IN ($idList)");

    $results = [];

    foreach ($urls as $queueItem) {
        $auditResult = auditUrl($queueItem['url'], $queueItem['id'], $maxRetries);
        $results[] = $auditResult;

        if ($auditResult['success']) {
            // Mark as completed
            $db->exec("UPDATE queue SET status = 'completed', completed_at = datetime('now') WHERE id = " . $queueItem['id']);
        } else {
            // Check retry count
            $retryCount = $queueItem['retry_count'] + 1;
            if ($retryCount < $maxRetries) {
                // Put back in queue for retry
                $stmt = $db->prepare("UPDATE queue SET status = 'pending', retry_count = :retry, error_message = :error WHERE id = :id");
                $stmt->bindValue(':retry', $retryCount, SQLITE3_INTEGER);
                $stmt->bindValue(':error', $auditResult['error'], SQLITE3_TEXT);
                $stmt->bindValue(':id', $queueItem['id'], SQLITE3_INTEGER);
                $stmt->execute();
            } else {
                // Mark as failed after max retries
                $stmt = $db->prepare("UPDATE queue SET status = 'failed', completed_at = datetime('now'), error_message = :error WHERE id = :id");
                $stmt->bindValue(':error', $auditResult['error'], SQLITE3_TEXT);
                $stmt->bindValue(':id', $queueItem['id'], SQLITE3_INTEGER);
                $stmt->execute();
            }
        }
    }

    echo json_encode([
        'status' => 'processed',
        'processed' => count($results),
        'results' => $results,
        'remaining' => getQueueCount('pending'),
        'counts' => [
            'pending' => getQueueCount('pending'),
            'processing' => getQueueCount('processing'),
            'completed' => getQueueCount('completed'),
            'failed' => getQueueCount('failed')
        ]
    ]);
}

/**
 * Audit a single URL and store results
 */
function auditUrl($url, $queueId, $maxRetries = 3) {
    global $db;

    $domain = parse_url($url, PHP_URL_HOST);

    try {
        // Step 1: Detect website types
        $detectResult = callAuditApi($url, 'detect_types');

        if (!$detectResult || isset($detectResult['error'])) {
            return [
                'success' => false,
                'url' => $url,
                'error' => $detectResult['error'] ?? 'Failed to detect website types'
            ];
        }

        // audit.php returns 'detectedTypes' not 'types'
        $types = $detectResult['detectedTypes'] ?? $detectResult['types'] ?? [];
        $isEcommerce = false;
        $selectedTypes = [];

        // Auto-select types with confidence > 30% (lowered threshold for batch processing)
        foreach ($types as $type) {
            $confidence = $type['confidence'] ?? 0;
            $typeName = $type['type'] ?? '';

            if ($confidence >= 30) {
                $selectedTypes[] = $typeName;
                if ($typeName === 'ecommerce') {
                    $isEcommerce = true;
                }
            }
        }

        // If no types detected with decent confidence, default to checking all
        // For batch processing, we always want to check for e-commerce
        if (empty($selectedTypes)) {
            $selectedTypes = ['local_business', 'ecommerce', 'blog'];
            $isEcommerce = true; // Assume e-commerce for batch testing purposes
        }

        // Always include ecommerce in batch processing since that's what we're testing
        if (!in_array('ecommerce', $selectedTypes)) {
            $selectedTypes[] = 'ecommerce';
            $isEcommerce = true;
        }

        // Step 2: Run full audit (note: audit.php expects 'confirmedTypes' not 'types')
        $auditResult = callAuditApi($url, 'run_audit', ['confirmedTypes' => $selectedTypes]);

        if (!$auditResult || isset($auditResult['error'])) {
            return [
                'success' => false,
                'url' => $url,
                'error' => $auditResult['error'] ?? 'Failed to run audit'
            ];
        }

        // The audit result is wrapped in 'audit' key
        $audit = $auditResult['audit'] ?? $auditResult;

        // Extract product information
        // Note: audit.php returns 'productPageResults' inside 'audit'
        $productUrls = [];
        $productsFound = 0;
        $productDetectionSuccess = false;

        $productPages = $audit['productPageResults'] ?? [];
        if (!empty($productPages)) {
            $productsFound = count($productPages);
            $productDetectionSuccess = $productsFound > 0;

            foreach ($productPages as $page) {
                $productUrls[] = $page['url'] ?? '';
            }
        }

        // Get sample product URLs (first 3)
        $sampleProductUrls = array_slice($productUrls, 0, 3);

        // Extract required pages info
        // Note: audit.php returns 'discoveredPages' inside 'audit'
        $requiredPagesFound = 0;
        $requiredPagesTotal = 0;
        $hasContact = false;
        $hasAbout = false;
        $hasPrivacy = false;

        $discoveredPages = $audit['discoveredPages'] ?? [];
        if (!empty($discoveredPages)) {
            foreach ($discoveredPages as $page) {
                $requiredPagesTotal++;
                if (!empty($page['url'])) {
                    $requiredPagesFound++;
                    $pageType = strtolower($page['type'] ?? '');
                    if (strpos($pageType, 'contact') !== false) $hasContact = true;
                    if (strpos($pageType, 'about') !== false) $hasAbout = true;
                    if (strpos($pageType, 'privacy') !== false) $hasPrivacy = true;
                }
            }
        }

        // Get score from audit.score
        $scoreData = $audit['score'] ?? [];
        $overallScore = $scoreData['score'] ?? $scoreData['overall'] ?? 0;
        $homepageScore = $scoreData['homepageScore'] ?? 0;

        // Store result
        $stmt = $db->prepare('
            INSERT INTO results (
                queue_id, url, domain, website_types, is_ecommerce,
                product_detection_success, products_found, product_urls, sample_product_urls,
                homepage_score, overall_score, required_pages_found, required_pages_total,
                has_contact, has_about, has_privacy, raw_audit_data
            ) VALUES (
                :queue_id, :url, :domain, :website_types, :is_ecommerce,
                :product_success, :products_found, :product_urls, :sample_urls,
                :homepage_score, :overall_score, :req_found, :req_total,
                :has_contact, :has_about, :has_privacy, :raw_data
            )
        ');

        $stmt->bindValue(':queue_id', $queueId, SQLITE3_INTEGER);
        $stmt->bindValue(':url', $url, SQLITE3_TEXT);
        $stmt->bindValue(':domain', $domain, SQLITE3_TEXT);
        $stmt->bindValue(':website_types', json_encode($selectedTypes), SQLITE3_TEXT);
        $stmt->bindValue(':is_ecommerce', $isEcommerce ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':product_success', $productDetectionSuccess ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':products_found', $productsFound, SQLITE3_INTEGER);
        $stmt->bindValue(':product_urls', json_encode($productUrls), SQLITE3_TEXT);
        $stmt->bindValue(':sample_urls', json_encode($sampleProductUrls), SQLITE3_TEXT);
        $stmt->bindValue(':homepage_score', $homepageScore, SQLITE3_FLOAT);
        $stmt->bindValue(':overall_score', $overallScore, SQLITE3_FLOAT);
        $stmt->bindValue(':req_found', $requiredPagesFound, SQLITE3_INTEGER);
        $stmt->bindValue(':req_total', $requiredPagesTotal, SQLITE3_INTEGER);
        $stmt->bindValue(':has_contact', $hasContact ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':has_about', $hasAbout ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':has_privacy', $hasPrivacy ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':raw_data', json_encode($auditResult), SQLITE3_TEXT);

        $stmt->execute();

        return [
            'success' => true,
            'url' => $url,
            'domain' => $domain,
            'is_ecommerce' => $isEcommerce,
            'product_detection_success' => $productDetectionSuccess,
            'products_found' => $productsFound,
            'sample_product_urls' => $sampleProductUrls,
            'overall_score' => $overallScore
        ];

    } catch (Exception $e) {
        return [
            'success' => false,
            'url' => $url,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Call the audit API using file_get_contents with proper headers
 */
function callAuditApi($url, $action, $extraParams = []) {
    $params = array_merge([
        'url' => $url,
        'action' => $action
    ], $extraParams);

    $jsonData = json_encode($params);

    // Build the URL - use the same host the request came from
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptDir = dirname($_SERVER['SCRIPT_NAME']);
    $auditUrl = "{$protocol}://{$host}{$scriptDir}/audit.php";

    // Create stream context for POST request
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n" .
                        "Content-Length: " . strlen($jsonData) . "\r\n" .
                        "User-Agent: BatchAuditor/1.0\r\n" .
                        "Accept: application/json\r\n",
            'content' => $jsonData,
            'timeout' => 180,
            'ignore_errors' => true
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false
        ]
    ]);

    $response = @file_get_contents($auditUrl, false, $context);

    if ($response === false) {
        $error = error_get_last();
        return ['error' => 'Request failed: ' . ($error['message'] ?? 'Unknown error')];
    }

    // Check HTTP response code from headers
    $httpCode = 200;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $header) {
            if (preg_match('/^HTTP\/\d+\.?\d*\s+(\d+)/', $header, $matches)) {
                $httpCode = intval($matches[1]);
                break;
            }
        }
    }

    if ($httpCode >= 400) {
        return ['error' => "HTTP error $httpCode: " . substr($response, 0, 500)];
    }

    // Try to find JSON in the output
    $jsonStart = strpos($response, '{');
    if ($jsonStart !== false) {
        $response = substr($response, $jsonStart);
    }

    $decoded = json_decode($response, true);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        return ['error' => 'Invalid JSON: ' . substr($response, 0, 500)];
    }

    return $decoded;
}

/**
 * Get results with filtering and search
 */
function getResults() {
    global $db;

    $limit = intval($_GET['limit'] ?? 50);
    $offset = intval($_GET['offset'] ?? 0);
    $search = $_GET['search'] ?? '';
    $filter = $_GET['filter'] ?? 'all'; // all, ecommerce, products_found, products_not_found, failed
    $sortBy = $_GET['sort'] ?? 'created_at';
    $sortDir = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

    $where = [];

    if (!empty($search)) {
        $searchEscaped = $db->escapeString($search);
        $where[] = "(url LIKE '%$searchEscaped%' OR domain LIKE '%$searchEscaped%')";
    }

    switch ($filter) {
        case 'ecommerce':
            $where[] = "is_ecommerce = 1";
            break;
        case 'products_found':
            $where[] = "is_ecommerce = 1 AND product_detection_success = 1";
            break;
        case 'products_not_found':
            $where[] = "is_ecommerce = 1 AND product_detection_success = 0";
            break;
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    // Validate sort column
    $allowedSorts = ['created_at', 'domain', 'overall_score', 'products_found', 'is_ecommerce'];
    if (!in_array($sortBy, $allowedSorts)) {
        $sortBy = 'created_at';
    }

    $result = $db->query("
        SELECT * FROM results
        $whereClause
        ORDER BY $sortBy $sortDir
        LIMIT $limit OFFSET $offset
    ");

    $items = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        // Decode JSON fields
        $row['website_types'] = json_decode($row['website_types'], true) ?? [];
        $row['product_urls'] = json_decode($row['product_urls'], true) ?? [];
        $row['sample_product_urls'] = json_decode($row['sample_product_urls'], true) ?? [];
        // Don't include raw_audit_data in list view for performance
        unset($row['raw_audit_data']);
        $items[] = $row;
    }

    // Get total count for pagination
    $countResult = $db->query("SELECT COUNT(*) FROM results $whereClause");
    $totalCount = $countResult->fetchArray()[0];

    echo json_encode([
        'items' => $items,
        'total' => $totalCount,
        'limit' => $limit,
        'offset' => $offset,
        'hasMore' => ($offset + $limit) < $totalCount
    ]);
}

/**
 * Get detailed result for a single URL
 */
function getResultDetail() {
    global $db;

    $id = intval($_GET['id'] ?? 0);

    $stmt = $db->prepare('SELECT * FROM results WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);

    if (!$row) {
        echo json_encode(['error' => 'Result not found']);
        return;
    }

    $row['website_types'] = json_decode($row['website_types'], true) ?? [];
    $row['product_urls'] = json_decode($row['product_urls'], true) ?? [];
    $row['sample_product_urls'] = json_decode($row['sample_product_urls'], true) ?? [];
    $row['raw_audit_data'] = json_decode($row['raw_audit_data'], true) ?? [];

    echo json_encode($row);
}

/**
 * Get error messages from failed queue items
 */
function getErrors() {
    global $db;

    $result = $db->query("
        SELECT id, url, error_message, retry_count, created_at, completed_at
        FROM queue
        WHERE status = 'failed' AND error_message IS NOT NULL
        ORDER BY completed_at DESC
        LIMIT 50
    ");

    $errors = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $errors[] = $row;
    }

    echo json_encode(['errors' => $errors]);
}

/**
 * Get overall statistics
 */
function getStats() {
    global $db;

    $stats = [];

    // Queue stats
    $stats['queue'] = [
        'pending' => getQueueCount('pending'),
        'processing' => getQueueCount('processing'),
        'completed' => getQueueCount('completed'),
        'failed' => getQueueCount('failed'),
        'total' => getQueueCount()
    ];

    // Results stats
    $result = $db->query("SELECT COUNT(*) FROM results");
    $stats['results']['total'] = $result->fetchArray()[0];

    $result = $db->query("SELECT COUNT(*) FROM results WHERE is_ecommerce = 1");
    $stats['results']['ecommerce'] = $result->fetchArray()[0];

    // Count of SITES with products detected
    $result = $db->query("SELECT COUNT(*) FROM results WHERE is_ecommerce = 1 AND product_detection_success = 1");
    $stats['results']['sites_with_products'] = $result->fetchArray()[0];

    // Count of SITES without products detected
    $result = $db->query("SELECT COUNT(*) FROM results WHERE is_ecommerce = 1 AND product_detection_success = 0");
    $stats['results']['sites_without_products'] = $result->fetchArray()[0];

    // TOTAL products found across all sites (sum, not count)
    $result = $db->query("SELECT COALESCE(SUM(products_found), 0) FROM results WHERE is_ecommerce = 1");
    $stats['results']['total_products_found'] = $result->fetchArray()[0];

    $result = $db->query("SELECT AVG(overall_score) FROM results WHERE overall_score > 0");
    $stats['results']['avg_score'] = round($result->fetchArray()[0] ?? 0, 1);

    $result = $db->query("SELECT AVG(products_found) FROM results WHERE is_ecommerce = 1");
    $stats['results']['avg_products_found'] = round($result->fetchArray()[0] ?? 0, 1);

    // Product detection rate (percentage of e-commerce sites where we found products)
    if ($stats['results']['ecommerce'] > 0) {
        $stats['results']['product_detection_rate'] = round(
            ($stats['results']['sites_with_products'] / $stats['results']['ecommerce']) * 100,
            1
        );
    } else {
        $stats['results']['product_detection_rate'] = 0;
    }

    // Keep old keys for backwards compatibility
    $stats['results']['products_detected'] = $stats['results']['sites_with_products'];
    $stats['results']['products_not_detected'] = $stats['results']['sites_without_products'];

    echo json_encode($stats);
}

/**
 * Clear pending queue items
 */
function clearQueue() {
    global $db;

    $status = $_GET['status'] ?? 'pending';

    if ($status === 'all') {
        $db->exec("DELETE FROM queue");
    } else {
        $db->exec("DELETE FROM queue WHERE status = '" . $db->escapeString($status) . "'");
    }

    echo json_encode(['success' => true, 'message' => 'Queue cleared']);
}

/**
 * Clear all results
 */
function clearResults() {
    global $db;

    $db->exec("DELETE FROM results");

    echo json_encode(['success' => true, 'message' => 'Results cleared']);
}

/**
 * Retry failed URLs
 */
function retryFailed() {
    global $db;

    $db->exec("UPDATE queue SET status = 'pending', retry_count = 0, error_message = NULL WHERE status = 'failed'");

    $count = $db->changes();

    echo json_encode([
        'success' => true,
        'retried' => $count,
        'message' => "$count URLs queued for retry"
    ]);
}

/**
 * Delete a single result
 */
function deleteResult() {
    global $db;

    $id = intval($_GET['id'] ?? 0);

    $db->exec("DELETE FROM results WHERE id = $id");

    echo json_encode(['success' => true]);
}

/**
 * Export results as JSON
 */
function exportResults() {
    global $db;

    $format = $_GET['format'] ?? 'json';

    $result = $db->query("SELECT * FROM results ORDER BY created_at DESC");

    $items = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $row['website_types'] = json_decode($row['website_types'], true) ?? [];
        $row['product_urls'] = json_decode($row['product_urls'], true) ?? [];
        $row['sample_product_urls'] = json_decode($row['sample_product_urls'], true) ?? [];
        unset($row['raw_audit_data']); // Exclude raw data from export
        $items[] = $row;
    }

    if ($format === 'csv') {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="batch_audit_results.csv"');

        $output = fopen('php://output', 'w');

        // Headers
        if (!empty($items)) {
            fputcsv($output, array_keys($items[0]));
        }

        // Data
        foreach ($items as $row) {
            // Convert arrays to strings for CSV
            $row['website_types'] = implode(', ', $row['website_types']);
            $row['product_urls'] = implode(', ', $row['product_urls']);
            $row['sample_product_urls'] = implode(', ', $row['sample_product_urls']);
            fputcsv($output, $row);
        }

        fclose($output);
    } else {
        echo json_encode([
            'exported_at' => date('Y-m-d H:i:s'),
            'total_results' => count($items),
            'results' => $items
        ], JSON_PRETTY_PRINT);
    }
}

/**
 * Helper: Get queue count by status
 */
function getQueueCount($status = null) {
    global $db;

    if ($status) {
        $result = $db->query("SELECT COUNT(*) FROM queue WHERE status = '" . $db->escapeString($status) . "'");
    } else {
        $result = $db->query("SELECT COUNT(*) FROM queue");
    }

    return $result->fetchArray()[0];
}

/**
 * Helper: Normalize URL
 */
function normalizeUrl($url) {
    $url = trim($url);

    // Add protocol if missing
    if (!preg_match('/^https?:\/\//i', $url)) {
        $url = 'https://' . $url;
    }

    // Ensure trailing slash for homepage URLs
    $parsed = parse_url($url);
    if (empty($parsed['path']) || $parsed['path'] === '/') {
        $url = rtrim($url, '/') . '/';
    }

    return $url;
}

$db->close();
