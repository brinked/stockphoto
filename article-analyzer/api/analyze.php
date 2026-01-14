<?php
require_once 'config.php';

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
$content = $input['content'] ?? '';
$metrics = $input['metrics'] ?? [];

// Check if this is a product page - product pages don't require text content
$pageType = $metrics['pageType'] ?? null;
$isProductPage = false;

if ($pageType !== null && isset($pageType['pageType'])) {
    $isProductPage = $pageType['pageType'] === 'product';
}

// If metrics exist but content is empty, allow it (likely a JS-heavy page)
$hasMetrics = !empty($metrics) && isset($metrics['wordCount']);

// Content is required only for articles without metrics
if (empty($content) && !$isProductPage && !$hasMetrics) {
    http_response_code(400);
    echo json_encode(['error' => 'Content is required']);
    exit;
}

// For pages with no content, set a placeholder
if (empty($content)) {
    $content = $isProductPage ? 'Product page - content analysis not applicable' : 'Page content could not be extracted';
}

// Load settings
$settings = loadSettings();

try {
    // Detect page type (article vs product)
    $pageType = $metrics['pageType'] ?? ['pageType' => 'article', 'confidence' => 0];
    $isProductPage = ($pageType['pageType'] ?? 'article') === 'product';

    // Calculate metrics-based score based on page type
    if ($isProductPage) {
        $metricsScore = calculateProductScore($metrics, $settings);
        $trustScore = calculateProductTrustScore($metrics, $settings);
    } else {
        $metricsScore = calculateMetricsScore($metrics, $settings);
        $trustScore = calculateTrustScore($metrics, $settings);
    }

    // Check if AI analysis is enabled
    $aiEnabled = $settings['ai_analysis']['enabled'] ?? true;

    if ($aiEnabled) {
        // Prepare the prompt for DeepSeek
        $prompt = buildAnalysisPrompt($content, $metrics, $url, $settings);

        // Call DeepSeek API
        $response = callDeepSeekAPI($prompt);

        // Parse the response
        $aiAnalysis = parseAIResponse($response);

        // Combine AI score with metrics score based on configured weight
        $aiWeight = $settings['ai_analysis']['weight'] / 100;
        $metricsWeight = 1 - $aiWeight;

        $combinedScore = round(
            ($aiAnalysis['overallScore'] * $aiWeight) +
            ($metricsScore['total'] * $metricsWeight)
        );

        // Build final analysis with AI scores
        $analysis = [
            'overallScore' => $combinedScore,
            'qualityScore' => $aiAnalysis['qualityScore'],
            'trustScore' => $trustScore['total'],
            'trustScoreAI' => $aiAnalysis['trustScore'],
            'depthScore' => $aiAnalysis['depthScore'],
            'practicalScore' => $aiAnalysis['practicalScore'],
            'originalityScore' => $aiAnalysis['originalityScore'],
            'summary' => $aiAnalysis['summary'],
            'metricsBreakdown' => $metricsScore['breakdown'],
            'metricsTotal' => $metricsScore['total'],
            'aiScore' => $aiAnalysis['overallScore'],
            'penalties' => $metricsScore['penalties'],
            'trustBreakdown' => $trustScore['breakdown'],
            'trustPenalties' => $trustScore['penalties'],
            'aiEnabled' => true,
            'pageType' => $pageType,
            'isProductPage' => $isProductPage,
            'productMetrics' => $isProductPage ? $metrics['productMetrics'] : null,
            'contentQuality' => [
                'readingLevel' => $metrics['readingLevel'] ?? null,
                'sentenceAnalysis' => $metrics['sentenceAnalysis'] ?? null,
                'keywordAnalysis' => $metrics['keywordAnalysis'] ?? null,
            ],
            'trustSignals' => [
                'isHTTPS' => $metrics['isHTTPS'] ?? false,
                'schemaMarkup' => $metrics['schemaMarkup'] ?? null,
                'contactInfo' => $metrics['contactInfo'] ?? null,
                'socialProof' => $metrics['socialProof'] ?? null,
                'authorDetails' => $metrics['authorDetails'] ?? null,
                'authoritativeLinks' => $metrics['authoritativeLinks'] ?? null,
                'adDensity' => $metrics['adDensity'] ?? null,
            ]
        ];
    } else {
        // AI is disabled - use only metrics-based scoring
        $analysis = [
            'overallScore' => $metricsScore['total'],
            'qualityScore' => $metricsScore['total'], // Use metrics score
            'trustScore' => $trustScore['total'],
            'trustScoreAI' => null,
            'depthScore' => null,
            'practicalScore' => null,
            'originalityScore' => null,
            'summary' => $isProductPage ? generateProductSummary($metrics, $metricsScore, $trustScore) : generateMetricsSummary($metrics, $metricsScore, $trustScore),
            'metricsBreakdown' => $metricsScore['breakdown'],
            'metricsTotal' => $metricsScore['total'],
            'aiScore' => null,
            'penalties' => $metricsScore['penalties'],
            'trustBreakdown' => $trustScore['breakdown'],
            'trustPenalties' => $trustScore['penalties'],
            'aiEnabled' => false,
            'pageType' => $pageType,
            'isProductPage' => $isProductPage,
            'productMetrics' => $isProductPage ? $metrics['productMetrics'] : null,
            'contentQuality' => [
                'readingLevel' => $metrics['readingLevel'] ?? null,
                'sentenceAnalysis' => $metrics['sentenceAnalysis'] ?? null,
                'keywordAnalysis' => $metrics['keywordAnalysis'] ?? null,
            ],
            'trustSignals' => [
                'isHTTPS' => $metrics['isHTTPS'] ?? false,
                'schemaMarkup' => $metrics['schemaMarkup'] ?? null,
                'contactInfo' => $metrics['contactInfo'] ?? null,
                'socialProof' => $metrics['socialProof'] ?? null,
                'authorDetails' => $metrics['authorDetails'] ?? null,
                'authoritativeLinks' => $metrics['authoritativeLinks'] ?? null,
                'adDensity' => $metrics['adDensity'] ?? null,
            ]
        ];
    }

    // Include display options in response
    $displayOptions = $settings['display_options'] ?? [
        'show_penalties' => ['enabled' => true],
        'show_score_breakdown' => ['enabled' => true]
    ];

    echo json_encode([
        'success' => true,
        'analysis' => $analysis,
        'displayOptions' => $displayOptions
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}

function loadSettings() {
    $settingsFile = __DIR__ . '/settings.json';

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
        'scoring_weights' => [
            'wordCount' => ['weight' => 15, 'thresholds' => ['excellent' => 2000, 'good' => 1000, 'average' => 500, 'poor' => 300]],
            'headings' => ['weight' => 10, 'thresholds' => ['excellent' => 6, 'good' => 4, 'average' => 2, 'poor' => 1]],
            'images' => ['weight' => 10, 'thresholds' => ['excellent' => 5, 'good' => 3, 'average' => 1, 'poor' => 0]],
            'videos' => ['weight' => 10, 'thresholds' => ['excellent' => 2, 'good' => 1, 'average' => 0, 'poor' => 0]],
            'tables' => ['weight' => 10, 'thresholds' => ['hasTable' => true]],
            'lists' => ['weight' => 5, 'thresholds' => ['hasList' => true]],
            'citations' => ['weight' => 15, 'thresholds' => ['hasCitation' => true]],
            'externalLinks' => ['weight' => 5, 'thresholds' => ['excellent' => 5, 'good' => 3, 'average' => 1, 'poor' => 0]],
            'authorInfo' => ['weight' => 10, 'thresholds' => ['hasAuthor' => true]],
            'paragraphStructure' => ['weight' => 10, 'thresholds' => ['excellent' => 80, 'good' => 50, 'average' => 30, 'poor' => 20]]
        ],
        'red_flags' => [
            'thinContent' => ['enabled' => true, 'threshold' => 300, 'penalty' => 20],
            'noAuthor' => ['enabled' => true, 'penalty' => 10],
            'noCitations' => ['enabled' => true, 'penalty' => 10],
            'noImages' => ['enabled' => true, 'penalty' => 5],
            'poorStructure' => ['enabled' => true, 'threshold' => 2, 'penalty' => 10]
        ],
        'ai_analysis' => ['enabled' => true, 'weight' => 50]
    ];
}

function calculateMetricsScore($metrics, $settings) {
    $breakdown = [];
    $totalScore = 0;
    $penalties = [];
    $weights = $settings['scoring_weights'];
    $redFlags = $settings['red_flags'];

    // Word Count
    $wordCount = $metrics['wordCount'] ?? 0;
    $wordScore = calculateThresholdScore($wordCount, $weights['wordCount']['thresholds']);
    $wordPoints = round($wordScore * $weights['wordCount']['weight'] / 100);
    $breakdown['wordCount'] = ['score' => $wordPoints, 'max' => $weights['wordCount']['weight'], 'value' => $wordCount];
    $totalScore += $wordPoints;

    // Headings
    $headingCount = $metrics['headingCount'] ?? 0;
    $headingScore = calculateThresholdScore($headingCount, $weights['headings']['thresholds']);
    $headingPoints = round($headingScore * $weights['headings']['weight'] / 100);
    $breakdown['headings'] = ['score' => $headingPoints, 'max' => $weights['headings']['weight'], 'value' => $headingCount];
    $totalScore += $headingPoints;

    // Images
    $imageCount = $metrics['imageCount'] ?? 0;
    $imageScore = calculateThresholdScore($imageCount, $weights['images']['thresholds']);
    $imagePoints = round($imageScore * $weights['images']['weight'] / 100);
    $breakdown['images'] = ['score' => $imagePoints, 'max' => $weights['images']['weight'], 'value' => $imageCount];
    $totalScore += $imagePoints;

    // Videos
    $videoCount = $metrics['videoCount'] ?? 0;
    $videoScore = calculateThresholdScore($videoCount, $weights['videos']['thresholds']);
    $videoPoints = round($videoScore * $weights['videos']['weight'] / 100);
    $breakdown['videos'] = ['score' => $videoPoints, 'max' => $weights['videos']['weight'], 'value' => $videoCount];
    $totalScore += $videoPoints;

    // Tables - prioritize comparison tables over simple data tables
    $hasTables = $metrics['hasTables'] ?? false;
    $hasComparisonTable = $metrics['hasComparisonTable'] ?? false;
    $usefulTableCount = $metrics['usefulTableCount'] ?? 0;

    // Scoring: Comparison tables get full points, useful tables get partial
    if ($hasComparisonTable) {
        $tablePoints = $weights['tables']['weight'];
        $tableValue = 'Comparison (' . $usefulTableCount . ')';
    } elseif ($hasTables) {
        $tablePoints = round($weights['tables']['weight'] * 0.6); // 60% for non-comparison data tables
        $tableValue = 'Data Table (' . $usefulTableCount . ')';
    } else {
        $tablePoints = 0;
        $tableValue = 'No';
    }
    $breakdown['tables'] = ['score' => $tablePoints, 'max' => $weights['tables']['weight'], 'value' => $tableValue];
    $totalScore += $tablePoints;

    // Lists (boolean)
    $hasLists = $metrics['hasLists'] ?? false;
    $listPoints = $hasLists ? $weights['lists']['weight'] : 0;
    $breakdown['lists'] = ['score' => $listPoints, 'max' => $weights['lists']['weight'], 'value' => $hasLists ? 'Yes' : 'No'];
    $totalScore += $listPoints;

    // Citations (boolean)
    $hasCitations = $metrics['hasCitations'] ?? false;
    $citationPoints = $hasCitations ? $weights['citations']['weight'] : 0;
    $breakdown['citations'] = ['score' => $citationPoints, 'max' => $weights['citations']['weight'], 'value' => $hasCitations ? 'Yes' : 'No'];
    $totalScore += $citationPoints;

    // External Links
    $externalLinks = $metrics['externalLinkCount'] ?? 0;
    $linkScore = calculateThresholdScore($externalLinks, $weights['externalLinks']['thresholds']);
    $linkPoints = round($linkScore * $weights['externalLinks']['weight'] / 100);
    $breakdown['externalLinks'] = ['score' => $linkPoints, 'max' => $weights['externalLinks']['weight'], 'value' => $externalLinks];
    $totalScore += $linkPoints;

    // Author Info (boolean)
    $hasAuthor = $metrics['hasAuthor'] ?? false;
    $authorPoints = $hasAuthor ? $weights['authorInfo']['weight'] : 0;
    $breakdown['authorInfo'] = ['score' => $authorPoints, 'max' => $weights['authorInfo']['weight'], 'value' => $hasAuthor ? 'Yes' : 'No'];
    $totalScore += $authorPoints;

    // Paragraph Structure
    $avgParagraph = $metrics['avgParagraphLength'] ?? 0;
    $paragraphScore = calculateThresholdScore($avgParagraph, $weights['paragraphStructure']['thresholds']);
    $paragraphPoints = round($paragraphScore * $weights['paragraphStructure']['weight'] / 100);
    $breakdown['paragraphStructure'] = ['score' => $paragraphPoints, 'max' => $weights['paragraphStructure']['weight'], 'value' => $avgParagraph];
    $totalScore += $paragraphPoints;

    // Apply penalties (red flags)
    $totalPenalty = 0;

    // Thin content penalty
    if ($redFlags['thinContent']['enabled'] && $wordCount < $redFlags['thinContent']['threshold']) {
        $penalty = $redFlags['thinContent']['penalty'];
        $penalties[] = ['name' => 'Thin Content', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No author penalty
    if ($redFlags['noAuthor']['enabled'] && !$hasAuthor) {
        $penalty = $redFlags['noAuthor']['penalty'];
        $penalties[] = ['name' => 'No Author', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No citations penalty
    if ($redFlags['noCitations']['enabled'] && !$hasCitations) {
        $penalty = $redFlags['noCitations']['penalty'];
        $penalties[] = ['name' => 'No Citations', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No images penalty
    if ($redFlags['noImages']['enabled'] && $imageCount === 0) {
        $penalty = $redFlags['noImages']['penalty'];
        $penalties[] = ['name' => 'No Images', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // Poor structure penalty
    if ($redFlags['poorStructure']['enabled'] && $headingCount < $redFlags['poorStructure']['threshold']) {
        $penalty = $redFlags['poorStructure']['penalty'];
        $penalties[] = ['name' => 'Poor Structure', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // Calculate final score
    $finalScore = max(0, min(100, $totalScore - $totalPenalty));

    return [
        'total' => $finalScore,
        'breakdown' => $breakdown,
        'penalties' => $penalties,
        'rawScore' => $totalScore,
        'totalPenalty' => $totalPenalty
    ];
}

function calculateThresholdScore($value, $thresholds) {
    // For boolean thresholds
    if (isset($thresholds['hasTable']) || isset($thresholds['hasList']) ||
        isset($thresholds['hasCitation']) || isset($thresholds['hasAuthor'])) {
        return $value ? 100 : 0;
    }

    // For numeric thresholds
    if ($value >= $thresholds['excellent']) {
        return 100;
    } elseif ($value >= $thresholds['good']) {
        return 75;
    } elseif ($value >= $thresholds['average']) {
        return 50;
    } elseif ($value >= $thresholds['poor']) {
        return 25;
    }
    return 0;
}

function buildAnalysisPrompt($content, $metrics, $url, $settings) {
    $metricsJson = json_encode($metrics, JSON_PRETTY_PRINT);

    // Truncate content if too long
    if (strlen($content) > 8000) {
        $content = substr($content, 0, 8000) . '... [content truncated]';
    }

    $prompt = <<<PROMPT
You are an expert content quality analyst. Analyze the following article for its helpfulness and trustworthiness.

URL: $url

ARTICLE METRICS:
$metricsJson

ARTICLE CONTENT (excerpt):
$content

Based on the content and metrics, provide a comprehensive analysis with the following JSON structure:

{
    "overallScore": <number 0-100>,
    "qualityScore": <number 0-100>,
    "trustScore": <number 0-100>,
    "depthScore": <number 0-100>,
    "practicalScore": <number 0-100>,
    "originalityScore": <number 0-100>,
    "summary": "<detailed analysis text with multiple paragraphs>"
}

SCORING CRITERIA:

**Overall Score (0-100)**: Combined assessment of how helpful this article is to readers.

**Content Quality (0-100)**:
- Is the writing clear and well-structured?
- Does it flow logically?
- Is it free of grammatical errors?
- Is the formatting appropriate?

**Trustworthiness (0-100)**:
- Does it cite sources or provide evidence?
- Does the author demonstrate expertise?
- Are claims backed by data or research?
- Does it acknowledge limitations or counterarguments?
- Is there clear authorship?

**Depth (0-100)**:
- Does it cover the topic comprehensively?
- Does it go beyond surface-level information?
- Does it provide detailed explanations?
- Does it address edge cases or nuances?

**Practicality (0-100)**:
- Does it provide actionable advice?
- Can readers apply the information?
- Are there examples, tutorials, or step-by-step guides?
- Does it solve real problems?

**Originality (0-100)**:
- Does it offer unique insights or perspectives?
- Is it more than just rehashed content from other sources?
- Does it provide original research, data, or analysis?
- Does it add value beyond what's commonly available?

RED FLAGS TO CONSIDER:
- Thin content (< 500 words for complex topics)
- Keyword stuffing or unnatural writing
- No author attribution
- No sources or citations for factual claims
- Excessive ads or affiliate content indicators
- Clickbait-style writing
- Generic advice without specifics
- Outdated information

In your summary, specifically address:
1. What makes this article helpful or unhelpful
2. Signs of trustworthiness or lack thereof
3. Whether this appears to be genuine helpful content vs. content made primarily for SEO/rankings
4. Specific strengths and weaknesses
5. Who would benefit from this article
6. Recommendations for improvement

Respond ONLY with the JSON object, no additional text.
PROMPT;

    return $prompt;
}

function callDeepSeekAPI($prompt) {
    $ch = curl_init();

    $payload = [
        'model' => 'deepseek-chat',
        'messages' => [
            [
                'role' => 'system',
                'content' => 'You are an expert content quality analyst. Always respond with valid JSON only.'
            ],
            [
                'role' => 'user',
                'content' => $prompt
            ]
        ],
        'temperature' => 0.3,
        'max_tokens' => 2000
    ];

    curl_setopt_array($ch, [
        CURLOPT_URL => DEEPSEEK_API_URL,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . DEEPSEEK_API_KEY
        ],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_SSL_VERIFYPEER => false
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    curl_close($ch);

    if ($error) {
        throw new Exception('API request failed: ' . $error);
    }

    if ($httpCode !== 200) {
        $responseData = json_decode($response, true);
        $errorMessage = $responseData['error']['message'] ?? 'API returned status ' . $httpCode;
        throw new Exception('DeepSeek API error: ' . $errorMessage);
    }

    return $response;
}

function calculateTrustScore($metrics, $settings) {
    $breakdown = [];
    $totalScore = 0;
    $penalties = [];
    $maxScore = 0;

    $trustWeights = $settings['trust_weights'] ?? [];
    $trustPenalties = $settings['trust_penalties'] ?? [];

    // HTTPS Security
    if (isset($trustWeights['https'])) {
        $weight = $trustWeights['https']['weight'];
        $maxScore += $weight;
        $isHTTPS = $metrics['isHTTPS'] ?? false;
        $points = $isHTTPS ? $weight : 0;
        $breakdown['https'] = ['score' => $points, 'max' => $weight, 'value' => $isHTTPS ? 'Yes' : 'No'];
        $totalScore += $points;
    }

    // Schema Markup
    if (isset($trustWeights['schemaMarkup'])) {
        $weight = $trustWeights['schemaMarkup']['weight'];
        $maxScore += $weight;
        $schemaCount = 0;
        if (isset($metrics['schemaMarkup'])) {
            $schemaCount = count($metrics['schemaMarkup']['types'] ?? []);
        }
        $schemaScore = calculateThresholdScore($schemaCount, $trustWeights['schemaMarkup']['thresholds']);
        $points = round($schemaScore * $weight / 100);
        $breakdown['schemaMarkup'] = ['score' => $points, 'max' => $weight, 'value' => $schemaCount . ' types'];
        $totalScore += $points;
    }

    // Author Bio/Details
    if (isset($trustWeights['authorBio'])) {
        $weight = $trustWeights['authorBio']['weight'];
        $maxScore += $weight;
        $authorScore = 0;
        if (isset($metrics['authorDetails'])) {
            $authorScore = $metrics['authorDetails']['score'] ?? 0;
        }
        $bioScore = calculateThresholdScore($authorScore, $trustWeights['authorBio']['thresholds']);
        $points = round($bioScore * $weight / 100);
        $breakdown['authorBio'] = ['score' => $points, 'max' => $weight, 'value' => $authorScore . '/5'];
        $totalScore += $points;
    }

    // Contact Information
    if (isset($trustWeights['contactInfo'])) {
        $weight = $trustWeights['contactInfo']['weight'];
        $maxScore += $weight;
        $contactCount = 0;
        if (isset($metrics['contactInfo'])) {
            if ($metrics['contactInfo']['hasEmail'] ?? false) $contactCount++;
            if ($metrics['contactInfo']['hasPhone'] ?? false) $contactCount++;
            if ($metrics['contactInfo']['hasContactPage'] ?? false) $contactCount++;
        }
        $contactScore = calculateThresholdScore($contactCount, $trustWeights['contactInfo']['thresholds']);
        $points = round($contactScore * $weight / 100);
        $breakdown['contactInfo'] = ['score' => $points, 'max' => $weight, 'value' => $contactCount . '/3'];
        $totalScore += $points;
    }

    // Authoritative Sources
    if (isset($trustWeights['authoritativeLinks'])) {
        $weight = $trustWeights['authoritativeLinks']['weight'];
        $maxScore += $weight;
        $authLinks = isset($metrics['authoritativeLinks']) ? ($metrics['authoritativeLinks']['count'] ?? 0) : 0;
        $authScore = calculateThresholdScore($authLinks, $trustWeights['authoritativeLinks']['thresholds']);
        $points = round($authScore * $weight / 100);
        $breakdown['authoritativeLinks'] = ['score' => $points, 'max' => $weight, 'value' => $authLinks];
        $totalScore += $points;
    }

    // Social Proof
    if (isset($trustWeights['socialProof'])) {
        $weight = $trustWeights['socialProof']['weight'];
        $maxScore += $weight;
        $socialCount = 0;
        if (isset($metrics['socialProof'])) {
            if ($metrics['socialProof']['hasComments'] ?? false) $socialCount++;
            if ($metrics['socialProof']['hasShareButtons'] ?? false) $socialCount++;
            if ($metrics['socialProof']['hasSocialLinks'] ?? false) $socialCount++;
        }
        $socialScore = calculateThresholdScore($socialCount, $trustWeights['socialProof']['thresholds']);
        $points = round($socialScore * $weight / 100);
        $breakdown['socialProof'] = ['score' => $points, 'max' => $weight, 'value' => $socialCount . '/3'];
        $totalScore += $points;
    }

    // About Us Page
    if (isset($trustWeights['aboutPage'])) {
        $weight = $trustWeights['aboutPage']['weight'];
        $maxScore += $weight;
        $hasAbout = $metrics['hasAboutPage'] ?? false;
        $points = $hasAbout ? $weight : 0;
        $breakdown['aboutPage'] = ['score' => $points, 'max' => $weight, 'value' => $hasAbout ? 'Yes' : 'No'];
        $totalScore += $points;
    }

    // Terms & Conditions Page
    if (isset($trustWeights['termsPage'])) {
        $weight = $trustWeights['termsPage']['weight'];
        $maxScore += $weight;
        $hasTerms = $metrics['hasTermsPage'] ?? false;
        $points = $hasTerms ? $weight : 0;
        $breakdown['termsPage'] = ['score' => $points, 'max' => $weight, 'value' => $hasTerms ? 'Yes' : 'No'];
        $totalScore += $points;
    }

    // Privacy Policy Page
    if (isset($trustWeights['privacyPolicy'])) {
        $weight = $trustWeights['privacyPolicy']['weight'];
        $maxScore += $weight;
        $hasPrivacy = $metrics['hasPrivacyPolicy'] ?? false;
        $points = $hasPrivacy ? $weight : 0;
        $breakdown['privacyPolicy'] = ['score' => $points, 'max' => $weight, 'value' => $hasPrivacy ? 'Yes' : 'No'];
        $totalScore += $points;
    }

    // Cookies Policy Page
    if (isset($trustWeights['cookiesPolicy'])) {
        $weight = $trustWeights['cookiesPolicy']['weight'];
        $maxScore += $weight;
        $hasCookies = $metrics['hasCookiesPolicy'] ?? false;
        $points = $hasCookies ? $weight : 0;
        $breakdown['cookiesPolicy'] = ['score' => $points, 'max' => $weight, 'value' => $hasCookies ? 'Yes' : 'No'];
        $totalScore += $points;
    }

    // Contact Page
    if (isset($trustWeights['contactPage'])) {
        $weight = $trustWeights['contactPage']['weight'];
        $maxScore += $weight;
        $hasContact = $metrics['hasContactPage'] ?? false;
        $points = $hasContact ? $weight : 0;
        $breakdown['contactPage'] = ['score' => $points, 'max' => $weight, 'value' => $hasContact ? 'Yes' : 'No'];
        $totalScore += $points;
    }

    // Last Updated Date
    if (isset($trustWeights['lastUpdated'])) {
        $weight = $trustWeights['lastUpdated']['weight'];
        $maxScore += $weight;
        $hasDate = isset($metrics['lastUpdated']) && isset($metrics['lastUpdated']['date']) && $metrics['lastUpdated']['date'] !== null;
        $points = $hasDate ? $weight : 0;
        $breakdown['lastUpdated'] = ['score' => $points, 'max' => $weight, 'value' => $hasDate ? $metrics['lastUpdated']['date'] : 'Not found'];
        $totalScore += $points;
    }

    // Publish Date - visible dates get full points, schema-only gets partial
    if (isset($trustWeights['publishDate'])) {
        $weight = $trustWeights['publishDate']['weight'];
        $maxScore += $weight;
        $publishDateSource = $metrics['publishDateSource'] ?? null;
        $hasVisibleDate = $metrics['hasVisibleDate'] ?? false;
        $hasSchemaDate = $metrics['hasSchemaDate'] ?? false;

        $points = 0;
        $displayValue = 'Not found';

        if ($hasVisibleDate) {
            // Full points for visible date
            $points = $weight;
            $displayValue = 'Visible to readers';
        } elseif ($hasSchemaDate) {
            // Partial points for schema-only date
            $schemaPoints = $trustWeights['publishDate']['thresholds']['schema'] ?? round($weight * 0.4);
            $points = $schemaPoints;
            $displayValue = 'Schema only (not visible)';
        }

        $breakdown['publishDate'] = ['score' => $points, 'max' => $weight, 'value' => $displayValue];
        $totalScore += $points;
    }

    // Low Ad Density
    if (isset($trustWeights['adDensity'])) {
        $weight = $trustWeights['adDensity']['weight'];
        $maxScore += $weight;
        $adLevel = isset($metrics['adDensity']) ? ($metrics['adDensity']['density'] ?? 'unknown') : 'unknown';
        $points = 0;
        if ($adLevel === 'low' || $adLevel === 'none') {
            $points = $weight;
        } elseif ($adLevel === 'medium') {
            $points = round($weight / 2);
        }
        $breakdown['adDensity'] = ['score' => $points, 'max' => $weight, 'value' => ucfirst($adLevel)];
        $totalScore += $points;
    }

    // WHOIS Information Scoring
    $whoisScoring = $settings['whois_scoring'] ?? [];
    $whoisInfo = $metrics['whoisInfo'] ?? [];
    $isProductPage = ($metrics['pageType']['pageType'] ?? 'article') === 'product';

    // Public WHOIS bonus
    if (isset($whoisScoring['publicWhois']) && !empty($whoisInfo)) {
        $whoisWeight = $isProductPage
            ? ($whoisScoring['publicWhois']['productWeight'] ?? 20)
            : ($whoisScoring['publicWhois']['articleWeight'] ?? 10);
        $maxScore += $whoisWeight;

        $isPublic = $whoisInfo['isPublic'] ?? false;
        $points = $isPublic ? $whoisWeight : 0;
        $whoisStatus = $isPublic ? 'Public' : 'Private';
        if (isset($whoisInfo['error']) && $whoisInfo['error']) {
            $whoisStatus = 'Unknown';
        }
        $breakdown['publicWhois'] = ['score' => $points, 'max' => $whoisWeight, 'value' => $whoisStatus];
        $totalScore += $points;
    }

    // Registration years remaining bonus
    if (isset($whoisScoring['registrationYears']) && !empty($whoisInfo)) {
        $maxPoints = $whoisScoring['registrationYears']['maxPoints'] ?? 10;
        $pointsPerYear = $whoisScoring['registrationYears']['pointsPerYear'] ?? 1;
        $maxScore += $maxPoints;

        $yearsRemaining = $whoisInfo['registrationYearsRemaining'] ?? 0;
        $points = min($maxPoints, floor($yearsRemaining * $pointsPerYear));
        $expiryDisplay = $whoisInfo['expiryDate'] ?? 'Unknown';
        $breakdown['registrationYears'] = [
            'score' => $points,
            'max' => $maxPoints,
            'value' => $yearsRemaining > 0 ? $yearsRemaining . ' years (expires ' . $expiryDisplay . ')' : 'Unknown'
        ];
        $totalScore += $points;
    }

    // Domain age bonus
    if (isset($whoisScoring['domainAge']) && !empty($whoisInfo)) {
        $maxPoints = $whoisScoring['domainAge']['maxPoints'] ?? 5;
        $maxScore += $maxPoints;

        $domainAge = $whoisInfo['domainAge'] ?? 0;
        $thresholds = $whoisScoring['domainAge']['thresholds'] ?? ['excellent' => 10, 'good' => 5, 'average' => 2, 'poor' => 1];
        $ageScore = calculateThresholdScore($domainAge, $thresholds);
        $points = round($ageScore * $maxPoints / 100);
        $breakdown['domainAge'] = [
            'score' => $points,
            'max' => $maxPoints,
            'value' => $domainAge > 0 ? round($domainAge, 1) . ' years' : 'Unknown'
        ];
        $totalScore += $points;
    }

    // Apply trust penalties
    $totalPenalty = 0;

    // Excessive Ads Penalty
    if (isset($trustPenalties['excessiveAds']) && $trustPenalties['excessiveAds']['enabled']) {
        $adLevel = isset($metrics['adDensity']) ? ($metrics['adDensity']['density'] ?? 'unknown') : 'unknown';
        if ($adLevel === 'high') {
            $penalty = $trustPenalties['excessiveAds']['penalty'];
            $penalties[] = ['name' => 'Excessive Ads', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
    }

    // No HTTPS Penalty
    if (isset($trustPenalties['noHTTPS']) && $trustPenalties['noHTTPS']['enabled']) {
        $isHTTPS = $metrics['isHTTPS'] ?? false;
        if (!$isHTTPS) {
            $penalty = $trustPenalties['noHTTPS']['penalty'];
            $penalties[] = ['name' => 'No HTTPS', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
    }

    // No Author Penalty
    if (isset($trustPenalties['noAuthor']) && $trustPenalties['noAuthor']['enabled']) {
        $hasAuthor = $metrics['hasAuthor'] ?? false;
        if (!$hasAuthor) {
            $penalty = $trustPenalties['noAuthor']['penalty'];
            $penalties[] = ['name' => 'Anonymous Content', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
    }

    // Keyword Stuffing Penalty
    if (isset($trustPenalties['keywordStuffing']) && $trustPenalties['keywordStuffing']['enabled']) {
        $isStuffed = $metrics['keywordAnalysis']['isStuffed'] ?? false;
        if ($isStuffed) {
            $penalty = $trustPenalties['keywordStuffing']['penalty'];
            $penalties[] = ['name' => 'Keyword Stuffing', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
    }

    // No Contact Info Penalty
    if (isset($trustPenalties['noContact']) && $trustPenalties['noContact']['enabled']) {
        $hasContact = false;
        if (isset($metrics['contactInfo'])) {
            $hasContact = ($metrics['contactInfo']['hasEmail'] ?? false) ||
                         ($metrics['contactInfo']['hasPhone'] ?? false) ||
                         ($metrics['contactInfo']['hasContactPage'] ?? false);
        }
        if (!$hasContact) {
            $penalty = $trustPenalties['noContact']['penalty'];
            $penalties[] = ['name' => 'No Contact Info', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
    }

    // Affiliate Disclosure Penalties
    $affiliateInfo = $metrics['affiliateInfo'] ?? [];
    $hasAffiliateLinks = $affiliateInfo['hasAffiliateLinks'] ?? false;
    $hasDisclosure = $affiliateInfo['hasDisclosure'] ?? false;
    $disclosurePosition = $affiliateInfo['disclosurePosition'] ?? null;

    if ($hasAffiliateLinks) {
        // No disclosure at all - major penalty (-20)
        if (!$hasDisclosure && isset($trustPenalties['noAffiliateDisclosure']) && $trustPenalties['noAffiliateDisclosure']['enabled']) {
            $penalty = $trustPenalties['noAffiliateDisclosure']['penalty'];
            $penalties[] = ['name' => 'Missing Affiliate Disclosure', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
        // Disclosure exists but not before content - minor penalty (-10)
        elseif ($hasDisclosure && $disclosurePosition !== 'before_content' && isset($trustPenalties['lateAffiliateDisclosure']) && $trustPenalties['lateAffiliateDisclosure']['enabled']) {
            $penalty = $trustPenalties['lateAffiliateDisclosure']['penalty'];
            $penalties[] = ['name' => 'Late Affiliate Disclosure', 'penalty' => $penalty];
            $totalPenalty += $penalty;
        }
    }

    // Calculate percentage score
    $percentageScore = $maxScore > 0 ? round(($totalScore / $maxScore) * 100) : 0;

    // Apply penalties
    $finalScore = max(0, min(100, $percentageScore - $totalPenalty));

    return [
        'total' => $finalScore,
        'breakdown' => $breakdown,
        'penalties' => $penalties,
        'rawScore' => $totalScore,
        'maxScore' => $maxScore,
        'percentageScore' => $percentageScore,
        'totalPenalty' => $totalPenalty
    ];
}

/**
 * Calculate product page score based on e-commerce specific metrics
 */
function calculateProductScore($metrics, $settings) {
    $weights = $settings['product_scoring_weights'] ?? [];
    $redFlags = $settings['product_red_flags'] ?? [];
    $productMetrics = $metrics['productMetrics'] ?? [];

    $breakdown = [];
    $totalScore = 0;
    $penalties = [];
    $totalPenalty = 0;

    // Shipping Information Score
    $shippingInfo = $productMetrics['shippingInfo'] ?? [];
    $shippingCount = 0;
    if ($shippingInfo['hasShippingCost'] ?? false) $shippingCount++;
    if ($shippingInfo['hasFreeShipping'] ?? false) $shippingCount++;
    if ($shippingInfo['hasDeliveryEstimate'] ?? false) $shippingCount++;
    if ($shippingInfo['hasShippingPolicy'] ?? false) $shippingCount++;

    $shippingWeight = $weights['shippingInfo']['weight'] ?? 15;
    $shippingScore = calculateThresholdScore($shippingCount, $weights['shippingInfo']['thresholds'] ?? ['excellent' => 4, 'good' => 3, 'average' => 2, 'poor' => 1]);
    $shippingPoints = round($shippingScore * $shippingWeight / 100);
    $breakdown['shippingInfo'] = ['score' => $shippingPoints, 'max' => $shippingWeight, 'value' => $shippingCount . ' signals'];
    $totalScore += $shippingPoints;

    // Payment Methods Score
    $paymentInfo = $productMetrics['paymentMethods'] ?? [];
    $paymentCount = $paymentInfo['methodsCount'] ?? 0;
    $paymentWeight = $weights['paymentMethods']['weight'] ?? 10;
    $paymentScore = calculateThresholdScore($paymentCount, $weights['paymentMethods']['thresholds'] ?? ['excellent' => 4, 'good' => 3, 'average' => 2, 'poor' => 1]);
    $paymentPoints = round($paymentScore * $paymentWeight / 100);
    $paymentMethods = $paymentInfo['methods'] ?? [];
    $breakdown['paymentMethods'] = ['score' => $paymentPoints, 'max' => $paymentWeight, 'value' => $paymentCount > 0 ? implode(', ', array_slice($paymentMethods, 0, 3)) : 'None'];
    $totalScore += $paymentPoints;

    // Warranty/Guarantee Score
    $warrantyInfo = $productMetrics['warrantyInfo'] ?? [];
    $hasWarranty = ($warrantyInfo['hasWarranty'] ?? false) || ($warrantyInfo['hasGuarantee'] ?? false);
    $warrantyWeight = $weights['warrantyInfo']['weight'] ?? 12;
    $warrantyPoints = $hasWarranty ? $warrantyWeight : 0;
    $breakdown['warrantyInfo'] = ['score' => $warrantyPoints, 'max' => $warrantyWeight, 'value' => $hasWarranty ? ($warrantyInfo['warrantyText'] ?? 'Yes') : 'No'];
    $totalScore += $warrantyPoints;

    // Return Policy Score
    $returnPolicy = $productMetrics['returnPolicy'] ?? [];
    $hasReturn = $returnPolicy['hasReturnPolicy'] ?? false;
    $returnWeight = $weights['returnPolicy']['weight'] ?? 15;
    $returnPoints = $hasReturn ? $returnWeight : 0;
    $returnValue = 'No';
    if ($hasReturn) {
        $returnValue = $returnPolicy['returnPeriod'] ?? 'Yes';
        if ($returnPolicy['hasFreeReturns'] ?? false) {
            $returnValue .= ' (Free Returns)';
        }
    }
    $breakdown['returnPolicy'] = ['score' => $returnPoints, 'max' => $returnWeight, 'value' => $returnValue];
    $totalScore += $returnPoints;

    // Product Specifications Score
    $productSpecs = $productMetrics['productSpecs'] ?? [];
    $specCount = $productSpecs['specCount'] ?? 0;
    $specsWeight = $weights['productSpecs']['weight'] ?? 15;
    $specsScore = calculateThresholdScore($specCount, $weights['productSpecs']['thresholds'] ?? ['excellent' => 10, 'good' => 6, 'average' => 3, 'poor' => 1]);
    $specsPoints = round($specsScore * $specsWeight / 100);
    $specDetails = [];
    if ($productSpecs['hasWeight'] ?? false) $specDetails[] = 'Weight';
    if ($productSpecs['hasDimensions'] ?? false) $specDetails[] = 'Dimensions';
    if ($productSpecs['hasMaterials'] ?? false) $specDetails[] = 'Materials';
    $breakdown['productSpecs'] = ['score' => $specsPoints, 'max' => $specsWeight, 'value' => $specCount > 0 ? $specCount . ' specs' . (count($specDetails) > 0 ? ' (' . implode(', ', $specDetails) . ')' : '') : 'None'];
    $totalScore += $specsPoints;

    // Customer Reviews Score
    $reviews = $productMetrics['productReviews'] ?? [];
    $reviewCount = $reviews['reviewCount'] ?? 0;
    $reviewsWeight = $weights['productReviews']['weight'] ?? 15;
    $reviewsScore = calculateThresholdScore($reviewCount, $weights['productReviews']['thresholds'] ?? ['excellent' => 50, 'good' => 20, 'average' => 5, 'poor' => 1]);
    $reviewsPoints = round($reviewsScore * $reviewsWeight / 100);
    $reviewValue = 'None';
    if ($reviews['hasReviews'] ?? false) {
        $reviewValue = $reviewCount ? $reviewCount . ' reviews' : 'Yes';
        if ($reviews['ratingValue'] ?? null) {
            $reviewValue .= ' (' . $reviews['ratingValue'] . '/5)';
        }
    }
    $breakdown['productReviews'] = ['score' => $reviewsPoints, 'max' => $reviewsWeight, 'value' => $reviewValue];
    $totalScore += $reviewsPoints;

    // Product Images Score (use existing imageCount from metrics)
    $imageCount = $metrics['imageCount'] ?? 0;
    $imagesWeight = $weights['productImages']['weight'] ?? 10;
    $imagesScore = calculateThresholdScore($imageCount, $weights['productImages']['thresholds'] ?? ['excellent' => 5, 'good' => 3, 'average' => 2, 'poor' => 1]);
    $imagesPoints = round($imagesScore * $imagesWeight / 100);
    $breakdown['productImages'] = ['score' => $imagesPoints, 'max' => $imagesWeight, 'value' => $imageCount];
    $totalScore += $imagesPoints;

    // Price Transparency Score
    $priceInfo = $productMetrics['priceInfo'] ?? [];
    $hasPrice = $priceInfo['hasPrice'] ?? false;
    $priceWeight = $weights['priceTransparency']['weight'] ?? 8;
    $pricePoints = $hasPrice ? $priceWeight : 0;
    $priceValue = 'Not displayed';
    if ($hasPrice) {
        $priceValue = $priceInfo['priceValue'] ? ($priceInfo['currency'] ?? '$') . $priceInfo['priceValue'] : 'Displayed';
        if ($priceInfo['hasSalePrice'] ?? false) {
            $priceValue .= ' (On Sale)';
        }
    }
    $breakdown['priceTransparency'] = ['score' => $pricePoints, 'max' => $priceWeight, 'value' => $priceValue];
    $totalScore += $pricePoints;

    // Apply Product-Specific Penalties
    // No Price penalty
    if (($redFlags['noPrice']['enabled'] ?? true) && !$hasPrice) {
        $penalty = $redFlags['noPrice']['penalty'] ?? 20;
        $penalties[] = ['name' => 'No Price Displayed', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No Return Policy penalty
    if (($redFlags['noReturnPolicy']['enabled'] ?? true) && !$hasReturn) {
        $penalty = $redFlags['noReturnPolicy']['penalty'] ?? 15;
        $penalties[] = ['name' => 'No Return Policy', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No Payment Info penalty
    if (($redFlags['noPaymentInfo']['enabled'] ?? true) && $paymentCount === 0) {
        $penalty = $redFlags['noPaymentInfo']['penalty'] ?? 10;
        $penalties[] = ['name' => 'No Payment Methods Shown', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No Product Images penalty
    if (($redFlags['noProductImages']['enabled'] ?? true) && $imageCount === 0) {
        $penalty = $redFlags['noProductImages']['penalty'] ?? 15;
        $penalties[] = ['name' => 'No Product Images', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // No Shipping Info penalty
    if (($redFlags['noShippingInfo']['enabled'] ?? true) && $shippingCount === 0) {
        $penalty = $redFlags['noShippingInfo']['penalty'] ?? 10;
        $penalties[] = ['name' => 'No Shipping Information', 'penalty' => $penalty];
        $totalPenalty += $penalty;
    }

    // Calculate final score
    $finalScore = max(0, min(100, $totalScore - $totalPenalty));

    return [
        'total' => $finalScore,
        'breakdown' => $breakdown,
        'penalties' => $penalties,
        'rawScore' => $totalScore,
        'totalPenalty' => $totalPenalty
    ];
}

/**
 * Calculate trust score specifically for product pages
 * Reuses contact, about, privacy, HTTPS, schema but excludes author-related metrics
 */
function calculateProductTrustScore($metrics, $settings) {
    $breakdown = [];
    $totalScore = 0;
    $penalties = [];
    $totalPenalty = 0;
    $maxScore = 0;

    // HTTPS (same as articles)
    $isHTTPS = $metrics['isHTTPS'] ?? false;
    $httpsWeight = 15;
    $maxScore += $httpsWeight;
    $httpsPoints = $isHTTPS ? $httpsWeight : 0;
    $breakdown['https'] = ['score' => $httpsPoints, 'max' => $httpsWeight, 'value' => $isHTTPS ? 'Secure' : 'Not Secure'];
    $totalScore += $httpsPoints;

    // Schema Markup (bonus for Product schema)
    $schemaMarkup = $metrics['schemaMarkup'] ?? [];
    $schemaWeight = 15;
    $maxScore += $schemaWeight;
    $schemaCount = $schemaMarkup['count'] ?? 0;
    $schemaTypes = $schemaMarkup['types'] ?? [];
    $hasProductSchema = in_array('Product Schema', $schemaTypes) || in_array('JSON-LD', $schemaTypes);
    // Give more credit for Product schema
    if ($hasProductSchema) {
        $schemaScore = 100;
    } elseif ($schemaCount >= 2) {
        $schemaScore = 75;
    } elseif ($schemaCount >= 1) {
        $schemaScore = 50;
    } else {
        $schemaScore = 0;
    }
    $schemaPoints = round($schemaScore * $schemaWeight / 100);
    $breakdown['schemaMarkup'] = ['score' => $schemaPoints, 'max' => $schemaWeight, 'value' => $schemaCount > 0 ? $schemaCount . ' types' : 'None'];
    $totalScore += $schemaPoints;

    // Contact Information (very important for products)
    $contactInfo = $metrics['contactInfo'] ?? [];
    $contactWeight = 20;
    $maxScore += $contactWeight;
    $contactCount = 0;
    if ($contactInfo['hasEmail'] ?? false) $contactCount++;
    if ($contactInfo['hasPhone'] ?? false) $contactCount++;
    if ($contactInfo['hasContactPage'] ?? false) $contactCount++;
    if ($contactInfo['hasAddress'] ?? false) $contactCount++;
    if ($contactCount >= 3) {
        $contactScore = 100;
    } elseif ($contactCount >= 2) {
        $contactScore = 75;
    } elseif ($contactCount >= 1) {
        $contactScore = 50;
    } else {
        $contactScore = 0;
    }
    $contactPoints = round($contactScore * $contactWeight / 100);
    $breakdown['contactInfo'] = ['score' => $contactPoints, 'max' => $contactWeight, 'value' => $contactCount . ' methods'];
    $totalScore += $contactPoints;

    // Social Proof (customer reviews count here too)
    $socialProof = $metrics['socialProof'] ?? [];
    $socialWeight = 10;
    $maxScore += $socialWeight;
    $socialCount = 0;
    if ($socialProof['hasComments'] ?? false) $socialCount++;
    if ($socialProof['hasShareButtons'] ?? false) $socialCount++;
    if ($socialProof['hasSocialLinks'] ?? false) $socialCount++;
    $productReviews = $metrics['productMetrics']['productReviews'] ?? [];
    if ($productReviews['hasReviews'] ?? false) $socialCount++;
    if ($productReviews['hasVerifiedReviews'] ?? false) $socialCount++;
    if ($socialCount >= 3) {
        $socialScore = 100;
    } elseif ($socialCount >= 2) {
        $socialScore = 75;
    } elseif ($socialCount >= 1) {
        $socialScore = 50;
    } else {
        $socialScore = 0;
    }
    $socialPoints = round($socialScore * $socialWeight / 100);
    $breakdown['socialProof'] = ['score' => $socialPoints, 'max' => $socialWeight, 'value' => $socialCount . ' signals'];
    $totalScore += $socialPoints;

    // Trust Pages (About, Terms, Privacy, Cookies)
    $aboutPage = $metrics['hasAboutPage'] ?? false;
    $termsPage = $metrics['hasTermsPage'] ?? false;
    $privacyPolicy = $metrics['hasPrivacyPolicy'] ?? false;
    $cookiesPolicy = $metrics['hasCookiesPolicy'] ?? false;

    // About Page
    $aboutWeight = 5;
    $maxScore += $aboutWeight;
    $aboutPoints = $aboutPage ? $aboutWeight : 0;
    $breakdown['aboutPage'] = ['score' => $aboutPoints, 'max' => $aboutWeight, 'value' => $aboutPage ? 'Found' : 'Not Found'];
    $totalScore += $aboutPoints;

    // Terms Page
    $termsWeight = 5;
    $maxScore += $termsWeight;
    $termsPoints = $termsPage ? $termsWeight : 0;
    $breakdown['termsPage'] = ['score' => $termsPoints, 'max' => $termsWeight, 'value' => $termsPage ? 'Found' : 'Not Found'];
    $totalScore += $termsPoints;

    // Privacy Policy (more important for e-commerce)
    $privacyWeight = 10;
    $maxScore += $privacyWeight;
    $privacyPoints = $privacyPolicy ? $privacyWeight : 0;
    $breakdown['privacyPolicy'] = ['score' => $privacyPoints, 'max' => $privacyWeight, 'value' => $privacyPolicy ? 'Found' : 'Not Found'];
    $totalScore += $privacyPoints;

    // Cookies Policy
    $cookiesWeight = 5;
    $maxScore += $cookiesWeight;
    $cookiesPoints = $cookiesPolicy ? $cookiesWeight : 0;
    $breakdown['cookiesPolicy'] = ['score' => $cookiesPoints, 'max' => $cookiesWeight, 'value' => $cookiesPolicy ? 'Found' : 'Not Found'];
    $totalScore += $cookiesPoints;

    // Ad Density (lower is better)
    $adDensity = $metrics['adDensity'] ?? [];
    $adWeight = 15;
    $maxScore += $adWeight;
    $density = $adDensity['density'] ?? 'none';
    if ($density === 'none' || $density === 'low') {
        $adScore = 100;
    } elseif ($density === 'medium') {
        $adScore = 50;
    } else {
        $adScore = 0;
    }
    $adPoints = round($adScore * $adWeight / 100);
    $breakdown['adDensity'] = ['score' => $adPoints, 'max' => $adWeight, 'value' => ucfirst($density)];
    $totalScore += $adPoints;

    // WHOIS Information (more important for e-commerce)
    $whoisScoring = $settings['whois_scoring'] ?? [];
    $whoisInfo = $metrics['whoisInfo'] ?? [];

    // Public WHOIS bonus (20 points for product pages)
    if (isset($whoisScoring['publicWhois']) && !empty($whoisInfo)) {
        $whoisWeight = $whoisScoring['publicWhois']['productWeight'] ?? 20;
        $maxScore += $whoisWeight;

        $isPublic = $whoisInfo['isPublic'] ?? false;
        $points = $isPublic ? $whoisWeight : 0;
        $whoisStatus = $isPublic ? 'Public' : 'Private';
        if (isset($whoisInfo['error']) && $whoisInfo['error']) {
            $whoisStatus = 'Unknown';
        }
        $breakdown['publicWhois'] = ['score' => $points, 'max' => $whoisWeight, 'value' => $whoisStatus];
        $totalScore += $points;
    }

    // Registration years remaining bonus
    if (isset($whoisScoring['registrationYears']) && !empty($whoisInfo)) {
        $maxPoints = $whoisScoring['registrationYears']['maxPoints'] ?? 10;
        $pointsPerYear = $whoisScoring['registrationYears']['pointsPerYear'] ?? 1;
        $maxScore += $maxPoints;

        $yearsRemaining = $whoisInfo['registrationYearsRemaining'] ?? 0;
        $points = min($maxPoints, floor($yearsRemaining * $pointsPerYear));
        $expiryDisplay = $whoisInfo['expiryDate'] ?? 'Unknown';
        $breakdown['registrationYears'] = [
            'score' => $points,
            'max' => $maxPoints,
            'value' => $yearsRemaining > 0 ? $yearsRemaining . ' years (expires ' . $expiryDisplay . ')' : 'Unknown'
        ];
        $totalScore += $points;
    }

    // Domain age bonus
    if (isset($whoisScoring['domainAge']) && !empty($whoisInfo)) {
        $maxPoints = $whoisScoring['domainAge']['maxPoints'] ?? 5;
        $maxScore += $maxPoints;

        $domainAge = $whoisInfo['domainAge'] ?? 0;
        $thresholds = $whoisScoring['domainAge']['thresholds'] ?? ['excellent' => 10, 'good' => 5, 'average' => 2, 'poor' => 1];
        $ageScore = calculateThresholdScore($domainAge, $thresholds);
        $points = round($ageScore * $maxPoints / 100);
        $breakdown['domainAge'] = [
            'score' => $points,
            'max' => $maxPoints,
            'value' => $domainAge > 0 ? round($domainAge, 1) . ' years' : 'Unknown'
        ];
        $totalScore += $points;
    }

    // Trust Penalties
    // No HTTPS
    if (!$isHTTPS) {
        $penalties[] = ['name' => 'No HTTPS Security', 'penalty' => 15];
        $totalPenalty += 15;
    }

    // Excessive Ads
    if ($density === 'high') {
        $penalties[] = ['name' => 'Excessive Ads', 'penalty' => 10];
        $totalPenalty += 10;
    }

    // No Contact Info
    if ($contactCount === 0) {
        $penalties[] = ['name' => 'No Contact Information', 'penalty' => 15];
        $totalPenalty += 15;
    }

    // No Privacy Policy (important for e-commerce)
    if (!$privacyPolicy) {
        $penalties[] = ['name' => 'No Privacy Policy', 'penalty' => 10];
        $totalPenalty += 10;
    }

    // Calculate percentage score
    $percentageScore = $maxScore > 0 ? round(($totalScore / $maxScore) * 100) : 0;

    // Apply penalties
    $finalScore = max(0, min(100, $percentageScore - $totalPenalty));

    return [
        'total' => $finalScore,
        'breakdown' => $breakdown,
        'penalties' => $penalties,
        'rawScore' => $totalScore,
        'maxScore' => $maxScore,
        'percentageScore' => $percentageScore,
        'totalPenalty' => $totalPenalty
    ];
}

function parseAIResponse($response) {
    $data = json_decode($response, true);

    if (!isset($data['choices'][0]['message']['content'])) {
        throw new Exception('Invalid API response structure');
    }

    $content = $data['choices'][0]['message']['content'];

    // Try to extract JSON from the response
    $content = trim($content);

    // Remove markdown code blocks if present
    if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/', $content, $matches)) {
        $content = $matches[1];
    }

    $analysis = json_decode($content, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        // If JSON parsing fails, try to create a basic response
        return [
            'overallScore' => 50,
            'qualityScore' => 50,
            'trustScore' => 50,
            'depthScore' => 50,
            'practicalScore' => 50,
            'originalityScore' => 50,
            'summary' => 'Unable to fully analyze the content. The AI response was not in the expected format. Raw response: ' . substr($content, 0, 500)
        ];
    }

    // Validate required fields
    $requiredFields = ['overallScore', 'qualityScore', 'trustScore', 'depthScore', 'practicalScore', 'originalityScore', 'summary'];
    foreach ($requiredFields as $field) {
        if (!isset($analysis[$field])) {
            $analysis[$field] = $field === 'summary' ? 'Analysis not available' : 50;
        }
    }

    // Ensure scores are within range
    $scoreFields = ['overallScore', 'qualityScore', 'trustScore', 'depthScore', 'practicalScore', 'originalityScore'];
    foreach ($scoreFields as $field) {
        $analysis[$field] = max(0, min(100, intval($analysis[$field])));
    }

    return $analysis;
}

function generateMetricsSummary($metrics, $metricsScore, $trustScore) {
    $summary = "**Metrics-Based Analysis** (AI analysis is disabled)\n\n";

    // Overall assessment
    $overallScore = $metricsScore['total'];
    if ($overallScore >= 80) {
        $summary .= "This article scores **excellent** based on content metrics. ";
    } elseif ($overallScore >= 60) {
        $summary .= "This article scores **good** based on content metrics. ";
    } elseif ($overallScore >= 40) {
        $summary .= "This article scores **average** based on content metrics. ";
    } else {
        $summary .= "This article scores **below average** based on content metrics. ";
    }

    // Word count
    $wordCount = $metrics['wordCount'] ?? 0;
    if ($wordCount >= 2000) {
        $summary .= "The article is comprehensive with {$wordCount} words. ";
    } elseif ($wordCount >= 1000) {
        $summary .= "The article has good length at {$wordCount} words. ";
    } elseif ($wordCount >= 500) {
        $summary .= "The article is moderately sized at {$wordCount} words. ";
    } else {
        $summary .= "The article is relatively short at {$wordCount} words. ";
    }

    $summary .= "\n\n";

    // Structure
    $headingCount = $metrics['headingCount'] ?? 0;
    $hasLists = $metrics['hasLists'] ?? false;
    $hasTables = $metrics['hasTables'] ?? false;

    $summary .= "**Structure:** ";
    $structurePoints = [];
    if ($headingCount > 0) {
        $structurePoints[] = "{$headingCount} headings";
    }
    if ($hasLists) {
        $structurePoints[] = "includes lists";
    }
    if ($hasTables) {
        $structurePoints[] = "includes tables";
    }
    $summary .= count($structurePoints) > 0 ? implode(", ", $structurePoints) . ". " : "Minimal structure detected. ";

    // Media
    $imageCount = $metrics['imageCount'] ?? 0;
    $videoCount = $metrics['videoCount'] ?? 0;
    if ($imageCount > 0 || $videoCount > 0) {
        $summary .= "Contains {$imageCount} images";
        if ($videoCount > 0) {
            $summary .= " and {$videoCount} videos";
        }
        $summary .= ". ";
    }

    $summary .= "\n\n";

    // Trust Score
    $trustTotal = $trustScore['total'];
    $summary .= "**Trust Score: {$trustTotal}/100** - ";
    if ($trustTotal >= 80) {
        $summary .= "Highly trustworthy based on security, authorship, and source quality signals.";
    } elseif ($trustTotal >= 60) {
        $summary .= "Good trust signals detected.";
    } elseif ($trustTotal >= 40) {
        $summary .= "Moderate trust signals. Some areas could be improved.";
    } else {
        $summary .= "Limited trust signals detected. Exercise caution.";
    }

    // Penalties
    if (!empty($metricsScore['penalties'])) {
        $summary .= "\n\n**Penalties Applied:** ";
        $penaltyNames = array_column($metricsScore['penalties'], 'reason');
        $summary .= implode(", ", $penaltyNames);
    }

    return $summary;
}

/**
 * Generate a summary for product pages when AI is disabled
 */
function generateProductSummary($metrics, $metricsScore, $trustScore) {
    $summary = "**Product Page Analysis** (AI analysis is disabled)\n\n";

    // Overall assessment
    $overallScore = $metricsScore['total'];
    if ($overallScore >= 80) {
        $summary .= "This product page scores **excellent** based on e-commerce best practices. ";
    } elseif ($overallScore >= 60) {
        $summary .= "This product page scores **good** based on e-commerce best practices. ";
    } elseif ($overallScore >= 40) {
        $summary .= "This product page scores **average** and has room for improvement. ";
    } else {
        $summary .= "This product page scores **below average** and is missing key elements. ";
    }

    $productMetrics = $metrics['productMetrics'] ?? [];

    // Key strengths
    $strengths = [];
    $shippingInfo = $productMetrics['shippingInfo'] ?? [];
    if ($shippingInfo['hasFreeShipping'] ?? false) {
        $strengths[] = "free shipping";
    } elseif ($shippingInfo['hasShippingCost'] ?? false) {
        $strengths[] = "clear shipping costs";
    }
    if ($shippingInfo['hasDeliveryEstimate'] ?? false) {
        $strengths[] = "delivery estimate";
    }

    $returnPolicy = $productMetrics['returnPolicy'] ?? [];
    if ($returnPolicy['hasReturnPolicy'] ?? false) {
        $strengths[] = "return policy (" . ($returnPolicy['returnPeriod'] ?? 'available') . ")";
    }

    $reviews = $productMetrics['productReviews'] ?? [];
    if ($reviews['hasReviews'] ?? false) {
        $reviewText = "customer reviews";
        if ($reviews['ratingValue'] ?? null) {
            $reviewText .= " (" . $reviews['ratingValue'] . "/5)";
        }
        $strengths[] = $reviewText;
    }

    $warrantyInfo = $productMetrics['warrantyInfo'] ?? [];
    if (($warrantyInfo['hasWarranty'] ?? false) || ($warrantyInfo['hasGuarantee'] ?? false)) {
        $strengths[] = "warranty/guarantee";
    }

    $paymentInfo = $productMetrics['paymentMethods'] ?? [];
    if (($paymentInfo['methodsCount'] ?? 0) > 0) {
        $strengths[] = count($paymentInfo['methods'] ?? []) . " payment options";
    }

    if (!empty($strengths)) {
        $summary .= "Key strengths include: " . implode(", ", $strengths) . ". ";
    }

    // Areas for improvement
    $improvements = [];
    $priceInfo = $productMetrics['priceInfo'] ?? [];
    if (!($priceInfo['hasPrice'] ?? false)) {
        $improvements[] = "no visible price";
    }
    if (!($returnPolicy['hasReturnPolicy'] ?? false)) {
        $improvements[] = "no return policy";
    }
    if (!($shippingInfo['hasShippingCost'] ?? false) && !($shippingInfo['hasFreeShipping'] ?? false)) {
        $improvements[] = "no shipping information";
    }
    if (($paymentInfo['methodsCount'] ?? 0) === 0) {
        $improvements[] = "no payment methods shown";
    }

    if (!empty($improvements)) {
        $summary .= "\n\nAreas for improvement: " . implode(", ", $improvements) . ".";
    }

    $summary .= "\n\n";

    // Trust Score
    $trustTotal = $trustScore['total'];
    $summary .= "**Trust Score: {$trustTotal}/100** - ";
    if ($trustTotal >= 80) {
        $summary .= "Highly trustworthy with good security and contact information.";
    } elseif ($trustTotal >= 60) {
        $summary .= "Good trust signals detected for e-commerce.";
    } elseif ($trustTotal >= 40) {
        $summary .= "Moderate trust signals. Consider verifying seller legitimacy.";
    } else {
        $summary .= "Limited trust signals. Exercise caution before purchasing.";
    }

    // Penalties
    if (!empty($metricsScore['penalties'])) {
        $summary .= "\n\n**Penalties Applied:** ";
        $penaltyNames = array_column($metricsScore['penalties'], 'name');
        $summary .= implode(", ", $penaltyNames);
    }

    return $summary;
}
