<?php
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

$settingsFile = __DIR__ . '/settings.json';
$defaultSettingsFile = __DIR__ . '/settings.default.json';

// Create default settings backup if it doesn't exist
if (!file_exists($defaultSettingsFile) && file_exists($settingsFile)) {
    copy($settingsFile, $defaultSettingsFile);
}

$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? '';

switch ($action) {
    case 'login':
        handleLogin($input, $settingsFile);
        break;

    case 'get_settings':
        getSettings($settingsFile);
        break;

    case 'save_settings':
        saveSettings($input, $settingsFile);
        break;

    case 'reset_defaults':
        resetDefaults($settingsFile, $defaultSettingsFile);
        break;

    case 'change_password':
        changePassword($input, $settingsFile);
        break;

    // Website Audit Settings Endpoints
    case 'get_audit_settings':
        getAuditSettings($settingsFile);
        break;

    case 'save_website_types':
        saveWebsiteTypes($input, $settingsFile);
        break;

    case 'save_required_pages':
        saveRequiredPages($input, $settingsFile);
        break;

    case 'save_homepage_factors':
        saveHomepageFactors($input, $settingsFile);
        break;

    case 'save_page_detection_patterns':
        savePageDetectionPatterns($input, $settingsFile);
        break;

    case 'save_severity_levels':
        saveSeverityLevels($input, $settingsFile);
        break;

    case 'test_pattern':
        testPattern($input);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action']);
}

function handleLogin($input, $settingsFile) {
    $password = $input['password'] ?? '';

    if (empty($password)) {
        echo json_encode(['success' => false, 'error' => 'Password is required']);
        return;
    }

    $settings = loadSettings($settingsFile);

    if ($password === $settings['admin_password']) {
        // Remove password from response
        unset($settings['admin_password']);
        echo json_encode(['success' => true, 'settings' => $settings]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Invalid password']);
    }
}

function getSettings($settingsFile) {
    $settings = loadSettings($settingsFile);
    unset($settings['admin_password']);
    echo json_encode(['success' => true, 'settings' => $settings]);
}

function saveSettings($input, $settingsFile) {
    $newSettings = $input['settings'] ?? null;

    if (!$newSettings) {
        echo json_encode(['success' => false, 'error' => 'No settings provided']);
        return;
    }

    // Load current settings to preserve password
    $currentSettings = loadSettings($settingsFile);
    $newSettings['admin_password'] = $currentSettings['admin_password'];

    // Validate weights total
    $totalWeight = 0;
    foreach ($newSettings['scoring_weights'] as $weight) {
        $totalWeight += $weight['weight'];
    }

    if ($totalWeight !== 100) {
        echo json_encode(['success' => false, 'error' => 'Scoring weights must total 100 (currently: ' . $totalWeight . ')']);
        return;
    }

    // Save settings
    if (file_put_contents($settingsFile, json_encode($newSettings, JSON_PRETTY_PRINT))) {
        unset($newSettings['admin_password']);
        echo json_encode(['success' => true, 'settings' => $newSettings]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to save settings']);
    }
}

function resetDefaults($settingsFile, $defaultSettingsFile) {
    if (file_exists($defaultSettingsFile)) {
        $defaultSettings = json_decode(file_get_contents($defaultSettingsFile), true);

        // Preserve current password
        $currentSettings = loadSettings($settingsFile);
        $defaultSettings['admin_password'] = $currentSettings['admin_password'];

        if (file_put_contents($settingsFile, json_encode($defaultSettings, JSON_PRETTY_PRINT))) {
            unset($defaultSettings['admin_password']);
            echo json_encode(['success' => true, 'settings' => $defaultSettings]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Failed to reset settings']);
        }
    } else {
        echo json_encode(['success' => false, 'error' => 'Default settings file not found']);
    }
}

function changePassword($input, $settingsFile) {
    $newPassword = $input['password'] ?? '';

    if (empty($newPassword)) {
        echo json_encode(['success' => false, 'error' => 'Password is required']);
        return;
    }

    if (strlen($newPassword) < 6) {
        echo json_encode(['success' => false, 'error' => 'Password must be at least 6 characters']);
        return;
    }

    $settings = loadSettings($settingsFile);
    $settings['admin_password'] = $newPassword;

    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to update password']);
    }
}

function loadSettings($settingsFile) {
    if (!file_exists($settingsFile)) {
        return getDefaultSettings();
    }

    $content = file_get_contents($settingsFile);
    $settings = json_decode($content, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        return getDefaultSettings();
    }

    return $settings;
}

function getDefaultSettings() {
    return [
        'admin_password' => 'admin123',
        'scoring_weights' => [
            'wordCount' => [
                'label' => 'Word Count',
                'weight' => 15,
                'thresholds' => ['excellent' => 2000, 'good' => 1000, 'average' => 500, 'poor' => 300],
                'description' => 'Longer, comprehensive articles tend to be more helpful'
            ],
            'headings' => [
                'label' => 'Heading Structure',
                'weight' => 10,
                'thresholds' => ['excellent' => 6, 'good' => 4, 'average' => 2, 'poor' => 1],
                'description' => 'Well-structured articles with clear headings are easier to navigate'
            ],
            'images' => [
                'label' => 'Images',
                'weight' => 10,
                'thresholds' => ['excellent' => 5, 'good' => 3, 'average' => 1, 'poor' => 0],
                'description' => 'Visual aids help explain complex topics'
            ],
            'videos' => [
                'label' => 'Videos',
                'weight' => 10,
                'thresholds' => ['excellent' => 2, 'good' => 1, 'average' => 0, 'poor' => 0],
                'description' => 'Video content adds significant value for tutorials and explanations'
            ],
            'tables' => [
                'label' => 'Comparison Tables',
                'weight' => 10,
                'thresholds' => ['hasTable' => true],
                'description' => 'Tables help organize and compare information'
            ],
            'lists' => [
                'label' => 'Lists (Bullet/Numbered)',
                'weight' => 5,
                'thresholds' => ['hasList' => true],
                'description' => 'Lists make content scannable and actionable'
            ],
            'citations' => [
                'label' => 'Citations/References',
                'weight' => 15,
                'thresholds' => ['hasCitation' => true],
                'description' => 'Citations indicate research-backed, trustworthy content'
            ],
            'externalLinks' => [
                'label' => 'External Links',
                'weight' => 5,
                'thresholds' => ['excellent' => 5, 'good' => 3, 'average' => 1, 'poor' => 0],
                'description' => 'Links to authoritative sources add credibility'
            ],
            'authorInfo' => [
                'label' => 'Author Information',
                'weight' => 10,
                'thresholds' => ['hasAuthor' => true],
                'description' => 'Clear authorship indicates accountability'
            ],
            'paragraphStructure' => [
                'label' => 'Paragraph Structure',
                'weight' => 10,
                'thresholds' => ['excellent' => 80, 'good' => 50, 'average' => 30, 'poor' => 20],
                'description' => 'Well-sized paragraphs (avg words) improve readability'
            ]
        ],
        'red_flags' => [
            'thinContent' => [
                'label' => 'Thin Content Penalty',
                'enabled' => true,
                'threshold' => 300,
                'penalty' => 20,
                'description' => 'Deduct points for articles under this word count'
            ],
            'noAuthor' => [
                'label' => 'No Author Penalty',
                'enabled' => true,
                'penalty' => 10,
                'description' => 'Deduct points when no author is identified'
            ],
            'noCitations' => [
                'label' => 'No Citations Penalty',
                'enabled' => true,
                'penalty' => 10,
                'description' => 'Deduct points when no citations/references found'
            ],
            'noImages' => [
                'label' => 'No Images Penalty',
                'enabled' => true,
                'penalty' => 5,
                'description' => 'Deduct points when no images are present'
            ],
            'poorStructure' => [
                'label' => 'Poor Structure Penalty',
                'enabled' => true,
                'threshold' => 2,
                'penalty' => 10,
                'description' => 'Deduct points when fewer than threshold headings'
            ]
        ],
        'ai_analysis' => [
            'enabled' => true,
            'weight' => 50,
            'description' => 'How much weight to give AI analysis vs metrics-based scoring (0-100)'
        ]
    ];
}

// ========================================
// Website Audit Admin Functions
// ========================================

/**
 * Get all audit-related settings
 */
function getAuditSettings($settingsFile) {
    $settings = loadSettings($settingsFile);

    $auditSettings = [
        'website_types' => $settings['website_types'] ?? [],
        'required_pages' => $settings['required_pages'] ?? [],
        'homepage_factors' => $settings['homepage_factors'] ?? [],
        'severity_levels' => $settings['severity_levels'] ?? [],
        'page_detection_patterns' => $settings['page_detection_patterns'] ?? []
    ];

    echo json_encode(['success' => true, 'settings' => $auditSettings]);
}

/**
 * Save website types configuration
 */
function saveWebsiteTypes($input, $settingsFile) {
    $websiteTypes = $input['website_types'] ?? null;

    if ($websiteTypes === null) {
        echo json_encode(['success' => false, 'error' => 'No website types provided']);
        return;
    }

    $settings = loadSettings($settingsFile);
    $settings['website_types'] = $websiteTypes;

    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to save settings']);
    }
}

/**
 * Save required pages configuration
 */
function saveRequiredPages($input, $settingsFile) {
    $requiredPages = $input['required_pages'] ?? null;

    if ($requiredPages === null) {
        echo json_encode(['success' => false, 'error' => 'No required pages provided']);
        return;
    }

    $settings = loadSettings($settingsFile);
    $settings['required_pages'] = $requiredPages;

    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to save settings']);
    }
}

/**
 * Save homepage factors configuration
 */
function saveHomepageFactors($input, $settingsFile) {
    $homepageFactors = $input['homepage_factors'] ?? null;

    if ($homepageFactors === null) {
        echo json_encode(['success' => false, 'error' => 'No homepage factors provided']);
        return;
    }

    $settings = loadSettings($settingsFile);
    $settings['homepage_factors'] = $homepageFactors;

    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to save settings']);
    }
}

/**
 * Save page detection patterns
 */
function savePageDetectionPatterns($input, $settingsFile) {
    $patterns = $input['page_detection_patterns'] ?? null;

    if ($patterns === null) {
        echo json_encode(['success' => false, 'error' => 'No patterns provided']);
        return;
    }

    $settings = loadSettings($settingsFile);
    $settings['page_detection_patterns'] = $patterns;

    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to save settings']);
    }
}

/**
 * Save severity levels configuration
 */
function saveSeverityLevels($input, $settingsFile) {
    $severityLevels = $input['severity_levels'] ?? null;

    if ($severityLevels === null) {
        echo json_encode(['success' => false, 'error' => 'No severity levels provided']);
        return;
    }

    $settings = loadSettings($settingsFile);
    $settings['severity_levels'] = $severityLevels;

    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to save settings']);
    }
}

/**
 * Test a regex pattern or CSS selector against sample content
 */
function testPattern($input) {
    $pattern = $input['pattern'] ?? '';
    $patternType = $input['pattern_type'] ?? 'regex'; // 'regex' or 'selector'
    $sampleContent = $input['sample_content'] ?? '';

    if (empty($pattern)) {
        echo json_encode(['success' => false, 'error' => 'Pattern is required']);
        return;
    }

    if (empty($sampleContent)) {
        echo json_encode(['success' => false, 'error' => 'Sample content is required']);
        return;
    }

    try {
        if ($patternType === 'regex') {
            // Test regex pattern
            $result = @preg_match('/' . $pattern . '/i', $sampleContent, $matches);

            if ($result === false) {
                $error = preg_last_error_msg();
                echo json_encode(['success' => false, 'error' => 'Invalid regex: ' . $error]);
                return;
            }

            echo json_encode([
                'success' => true,
                'matched' => $result === 1,
                'matches' => $matches ?? []
            ]);
        } else if ($patternType === 'selector') {
            // Test CSS selector by converting to XPath and testing
            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8">' . $sampleContent, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();

            $xpath = new DOMXPath($dom);
            $xpathQuery = cssToXpathSimple($pattern);

            try {
                $nodes = $xpath->query($xpathQuery);
                $matchCount = $nodes ? $nodes->length : 0;
                $matchedContent = [];

                if ($nodes) {
                    foreach ($nodes as $node) {
                        $matchedContent[] = trim($node->textContent);
                        if (count($matchedContent) >= 5) break; // Limit to 5 matches
                    }
                }

                echo json_encode([
                    'success' => true,
                    'matched' => $matchCount > 0,
                    'matchCount' => $matchCount,
                    'matches' => $matchedContent
                ]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => 'Invalid selector: ' . $e->getMessage()]);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid pattern type']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

/**
 * Simple CSS to XPath conversion for testing
 */
function cssToXpathSimple($selector) {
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

    // Handle [class*='value']
    if (preg_match('/^\[class\*=[\'"]([^\'"]+)[\'"]\]$/', $selector, $matches)) {
        return "//*[contains(@class, '{$matches[1]}')]";
    }

    // Handle simple element selector
    if (preg_match('/^[\w-]+$/', $selector)) {
        return "//{$selector}";
    }

    // Fallback
    return "//{$selector}";
}
