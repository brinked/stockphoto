<?php
/**
 * PageClassifier - Weighted Scoring Engine for Page Type Detection
 *
 * Classifies pages as: Product, Article, Category/Collection, or Other
 * Uses a multi-phase approach:
 *   Phase 1: Metadata Analysis (JSON-LD, OpenGraph, Meta tags)
 *   Phase 2: Structural/DOM Analysis
 *   Phase 3: Weighted Scoring Engine
 *   Phase 4: Collection vs Product Disambiguation
 */

class PageClassifier {

    private $html;
    private $dom;
    private $xpath;
    private $url;

    // Scores for each page type
    private $scores = [
        'product' => 0,
        'article' => 0,
        'category' => 0
    ];

    // Detailed signals found (for debugging/transparency)
    private $signals = [];

    // Classification threshold
    const CLASSIFICATION_THRESHOLD = 70;

    /**
     * Constructor
     */
    public function __construct($html, $url = '') {
        $this->html = $html;
        $this->url = $url;

        // Parse DOM
        $this->dom = new DOMDocument();
        $this->dom->preserveWhiteSpace = false;
        libxml_use_internal_errors(true);
        @$this->dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        $this->xpath = new DOMXPath($this->dom);
    }

    /**
     * Main classification method
     * Returns: ['type' => 'product|article|category|other', 'confidence' => 0-100, 'scores' => [...], 'signals' => [...]]
     */
    public function classify() {
        // Phase 1: Metadata Analysis (highest confidence)
        $this->analyzeMetadata();

        // Phase 2: Structural/DOM Analysis
        $this->analyzeDOMStructure();

        // Phase 3: URL Pattern Analysis
        $this->analyzeURLPatterns();

        // Phase 4: Collection vs Product Disambiguation
        $this->disambiguateCollectionVsProduct();

        // Determine final classification
        return $this->determineClassification();
    }

    /**
     * Phase 1: Metadata Analysis
     * JSON-LD, OpenGraph, and Meta tags are the "source of truth"
     */
    private function analyzeMetadata() {
        // 1. JSON-LD / Schema.org (Highest Confidence)
        $this->analyzeJsonLd();

        // 2. OpenGraph tags
        $this->analyzeOpenGraph();

        // 3. Meta tags
        $this->analyzeMetaTags();
    }

    /**
     * Extract and analyze JSON-LD structured data
     */
    private function analyzeJsonLd() {
        $jsonLdScripts = [];

        // Find all JSON-LD scripts
        if (preg_match_all('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $this->html, $matches)) {
            foreach ($matches[1] as $jsonContent) {
                $data = @json_decode($jsonContent, true);
                if ($data) {
                    $jsonLdScripts[] = $data;
                }
            }
        }

        // Count schema types
        $productSchemaCount = 0;
        $articleSchemaCount = 0;
        $collectionSchemaCount = 0;

        foreach ($jsonLdScripts as $schema) {
            $types = $this->extractSchemaTypes($schema);

            foreach ($types as $type) {
                $typeLower = strtolower($type);

                // Product indicators
                if ($typeLower === 'product') {
                    $productSchemaCount++;
                }

                // Article indicators
                if (in_array($typeLower, ['article', 'blogposting', 'newsarticle', 'technicalarticle', 'scholarlyarticle'])) {
                    $articleSchemaCount++;
                }

                // Collection/Category indicators
                if (in_array($typeLower, ['collectionpage', 'itemlist', 'offerlist', 'productcollection'])) {
                    $collectionSchemaCount++;
                }
            }
        }

        // Score based on schema counts
        if ($productSchemaCount === 1) {
            $this->addScore('product', 100, 'JSON-LD: Single Product schema');
        } elseif ($productSchemaCount > 1 && $productSchemaCount <= 3) {
            $this->addScore('product', 50, "JSON-LD: {$productSchemaCount} Product schemas (ambiguous)");
            $this->addScore('category', 30, "JSON-LD: Multiple Product schemas suggest listing");
        } elseif ($productSchemaCount > 3) {
            $this->addScore('category', 80, "JSON-LD: {$productSchemaCount} Product schemas (definitely a listing)");
            $this->addScore('product', -30, "JSON-LD: Too many Product schemas for single product page");
        }

        if ($articleSchemaCount === 1) {
            $this->addScore('article', 100, 'JSON-LD: Article/BlogPosting schema');
        } elseif ($articleSchemaCount > 1) {
            $this->addScore('article', 50, "JSON-LD: {$articleSchemaCount} Article schemas (blog listing?)");
        }

        if ($collectionSchemaCount > 0) {
            $this->addScore('category', 100, 'JSON-LD: CollectionPage/ItemList schema');
        }
    }

    /**
     * Recursively extract @type values from JSON-LD
     */
    private function extractSchemaTypes($data, &$types = []) {
        if (!is_array($data)) {
            return $types;
        }

        if (isset($data['@type'])) {
            $schemaType = $data['@type'];
            if (is_array($schemaType)) {
                $types = array_merge($types, $schemaType);
            } else {
                $types[] = $schemaType;
            }
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $this->extractSchemaTypes($value, $types);
            }
        }

        return $types;
    }

    /**
     * Analyze OpenGraph tags
     */
    private function analyzeOpenGraph() {
        // og:type
        $ogType = $this->getMetaContent('og:type', 'property');

        if ($ogType) {
            $ogTypeLower = strtolower($ogType);

            if ($ogTypeLower === 'product' || strpos($ogTypeLower, 'product') !== false) {
                $this->addScore('product', 60, "OpenGraph: og:type=\"{$ogType}\"");
            }

            if ($ogTypeLower === 'article' || strpos($ogTypeLower, 'article') !== false) {
                $this->addScore('article', 60, "OpenGraph: og:type=\"{$ogType}\"");
            }
        }

        // Product-specific OG tags
        if ($this->getMetaContent('product:price:amount', 'property') ||
            $this->getMetaContent('og:price:amount', 'property')) {
            $this->addScore('product', 40, 'OpenGraph: Product price tags present');
        }

        // Article-specific OG tags
        if ($this->getMetaContent('article:published_time', 'property') ||
            $this->getMetaContent('article:author', 'property')) {
            $this->addScore('article', 40, 'OpenGraph: Article metadata present');
        }
    }

    /**
     * Analyze other meta tags
     */
    private function analyzeMetaTags() {
        // Twitter card
        $twitterCard = $this->getMetaContent('twitter:card', 'name');
        if ($twitterCard) {
            if (strtolower($twitterCard) === 'product') {
                $this->addScore('product', 30, "Twitter: card=\"product\"");
            }
        }

        // Check for product-specific meta
        $nodes = $this->xpath->query('//meta[contains(@name, "product") or contains(@property, "product")]');
        if ($nodes && $nodes->length > 2) {
            $this->addScore('product', 20, "Meta: Multiple product-related meta tags");
        }
    }

    /**
     * Helper to get meta content
     */
    private function getMetaContent($name, $attribute = 'name') {
        $node = $this->xpath->query("//meta[@{$attribute}='{$name}']/@content")->item(0);
        return $node ? $node->nodeValue : null;
    }

    /**
     * Phase 2: DOM Structure Analysis
     */
    private function analyzeDOMStructure() {
        // Product signals
        $this->analyzeProductSignals();

        // Article signals
        $this->analyzeArticleSignals();

        // Category/Collection signals
        $this->analyzeCategorySignals();
    }

    /**
     * Analyze product-specific DOM elements
     */
    private function analyzeProductSignals() {
        // 1. Add to Cart buttons (THE key signal)
        $addToCartCount = $this->countAddToCartButtons();

        if ($addToCartCount === 1) {
            $this->addScore('product', 50, 'DOM: Single "Add to Cart" button');
        } elseif ($addToCartCount === 2) {
            // Could be main + sticky header
            $this->addScore('product', 40, 'DOM: 2 "Add to Cart" buttons (main + sticky?)');
        } elseif ($addToCartCount >= 3 && $addToCartCount <= 4) {
            $this->addScore('product', 20, "DOM: {$addToCartCount} Add to Cart buttons (borderline)");
            $this->addScore('category', 20, "DOM: Multiple Add to Cart buttons");
        } elseif ($addToCartCount >= 5) {
            $this->addScore('category', 60, "DOM: {$addToCartCount} Add to Cart buttons (definitely a listing)");
            $this->addScore('product', -40, "DOM: Too many Add to Cart buttons");
        }

        // 2. Price detection with context
        $priceInfo = $this->analyzePriceElements();
        if ($priceInfo['prominent_price']) {
            $this->addScore('product', 35, 'DOM: Prominent price element found');
        }
        if ($priceInfo['price_count'] >= 1 && $priceInfo['price_count'] <= 3) {
            $this->addScore('product', 20, "DOM: {$priceInfo['price_count']} price elements (single product)");
        } elseif ($priceInfo['price_count'] > 6) {
            $this->addScore('category', 40, "DOM: {$priceInfo['price_count']} price elements (listing)");
            $this->addScore('product', -20, "DOM: Too many price elements");
        }

        // 3. Product form elements (quantity selector, variant dropdowns)
        $formElements = $this->analyzeProductFormElements();
        if ($formElements['quantity_input']) {
            $this->addScore('product', 30, 'DOM: Quantity input found');
        }
        if ($formElements['variant_selectors'] >= 1) {
            $this->addScore('product', 25, "DOM: {$formElements['variant_selectors']} variant selector(s)");
        }

        // 4. Product gallery/images
        if ($this->hasProductGallery()) {
            $this->addScore('product', 25, 'DOM: Product image gallery detected');
        }

        // 5. Single-product page indicators (CSS classes)
        if ($this->hasSingleProductIndicators()) {
            $this->addScore('product', 35, 'DOM: Single-product CSS classes found');
        }

        // 6. Stock/Availability indicators
        if ($this->hasStockIndicators()) {
            $this->addScore('product', 20, 'DOM: Stock/availability indicator found');
        }

        // 7. SKU/Product ID visible
        if ($this->hasSkuIndicators()) {
            $this->addScore('product', 15, 'DOM: SKU/Product ID visible');
        }
    }

    /**
     * Count Add to Cart buttons
     */
    private function countAddToCartButtons() {
        $count = 0;

        // Text-based detection (case-insensitive)
        $buttonTexts = ['add to cart', 'add to bag', 'add to basket', 'buy now', 'purchase'];

        foreach ($buttonTexts as $text) {
            // Buttons with matching text
            $nodes = $this->xpath->query(
                "//button[contains(translate(., 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '{$text}')] | " .
                "//a[contains(translate(., 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '{$text}')] | " .
                "//input[contains(translate(@value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '{$text}')]"
            );
            if ($nodes) {
                $count += $nodes->length;
            }
        }

        // Class-based detection
        $classPatterns = [
            '//*[contains(@class, "add-to-cart")]',
            '//*[contains(@class, "add_to_cart")]',
            '//*[contains(@class, "addtocart")]',
            '//button[contains(@class, "single_add_to_cart")]',
            '//*[contains(@class, "btn-cart")]',
            '//*[contains(@class, "btn-add-cart")]'
        ];

        foreach ($classPatterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes) {
                $count += $nodes->length;
            }
        }

        return $count;
    }

    /**
     * Analyze price elements
     */
    private function analyzePriceElements() {
        $result = [
            'price_count' => 0,
            'prominent_price' => false
        ];

        // Count elements with "price" in class
        $priceNodes = $this->xpath->query('//*[contains(@class, "price")]');
        $result['price_count'] = $priceNodes ? $priceNodes->length : 0;

        // Check for prominent price (with specific ID or itemprop)
        $prominentPatterns = [
            '//*[@itemprop="price"]',
            '//*[@id="price"]',
            '//*[contains(@class, "product-price")]',
            '//*[contains(@class, "current-price")]',
            '//*[contains(@class, "sale-price")]'
        ];

        foreach ($prominentPatterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                $result['prominent_price'] = true;
                break;
            }
        }

        return $result;
    }

    /**
     * Analyze product form elements
     */
    private function analyzeProductFormElements() {
        $result = [
            'quantity_input' => false,
            'variant_selectors' => 0
        ];

        // Quantity input
        $qtyPatterns = [
            '//input[@type="number" and (contains(@name, "qty") or contains(@name, "quantity") or contains(@class, "qty"))]',
            '//input[contains(@class, "quantity")]',
            '//*[contains(@class, "quantity-selector")]'
        ];

        foreach ($qtyPatterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                $result['quantity_input'] = true;
                break;
            }
        }

        // Variant selectors (size, color, etc.)
        $variantPatterns = [
            '//select[contains(@name, "size") or contains(@name, "color") or contains(@name, "variant") or contains(@id, "size") or contains(@id, "color")]',
            '//*[contains(@class, "variant-selector")]',
            '//*[contains(@class, "product-option")]',
            '//*[contains(@class, "swatch")]'
        ];

        foreach ($variantPatterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes) {
                $result['variant_selectors'] += $nodes->length;
            }
        }

        return $result;
    }

    /**
     * Check for product image gallery
     */
    private function hasProductGallery() {
        $patterns = [
            '//*[contains(@class, "product-gallery")]',
            '//*[contains(@class, "product-images")]',
            '//*[contains(@class, "woocommerce-product-gallery")]',
            '//*[contains(@class, "product-thumbnails")]',
            '//*[contains(@class, "gallery-thumbs")]',
            '//*[@data-gallery]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for single-product CSS indicators
     */
    private function hasSingleProductIndicators() {
        $patterns = [
            '//body[contains(@class, "single-product")]',
            '//*[contains(@class, "single-product")]',
            '//*[contains(@class, "product-single")]',
            '//*[contains(@class, "product-detail")]',
            '//*[contains(@class, "product-page")]',
            '//*[contains(@class, "pdp-")]' // Product Detail Page
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for stock/availability indicators
     */
    private function hasStockIndicators() {
        // Check for itemprop availability
        $nodes = $this->xpath->query('//*[@itemprop="availability"]');
        if ($nodes && $nodes->length > 0) {
            return true;
        }

        // Check for stock-related text/classes
        $stockTexts = ['in stock', 'out of stock', 'available', 'sold out', 'limited stock', 'only .* left'];
        $bodyText = strtolower($this->getBodyText());

        foreach ($stockTexts as $text) {
            if (preg_match('/' . $text . '/i', $bodyText)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for SKU indicators
     */
    private function hasSkuIndicators() {
        $patterns = [
            '//*[@itemprop="sku"]',
            '//*[contains(@class, "sku")]',
            '//*[contains(@class, "product-id")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        // Check for "SKU:" text
        if (preg_match('/\bsku\s*[:#]/i', $this->html)) {
            return true;
        }

        return false;
    }

    /**
     * Analyze article-specific DOM elements
     */
    private function analyzeArticleSignals() {
        // 1. Text density (articles are text-heavy)
        $textStats = $this->analyzeTextDensity();

        if ($textStats['word_count'] >= 1000) {
            $this->addScore('article', 45, "DOM: High word count ({$textStats['word_count']} words)");
        } elseif ($textStats['word_count'] >= 500) {
            $this->addScore('article', 25, "DOM: Moderate word count ({$textStats['word_count']} words)");
        } elseif ($textStats['word_count'] < 200) {
            $this->addScore('article', -20, "DOM: Low word count ({$textStats['word_count']} words)");
        }

        // 2. Author attribution
        if ($this->hasAuthorAttribution()) {
            $this->addScore('article', 35, 'DOM: Author attribution found');
        }

        // 3. Date/time stamps
        if ($this->hasDateStamps()) {
            $this->addScore('article', 30, 'DOM: Publish/update date found');
        }

        // 4. Reading time indicator
        if ($this->hasReadingTime()) {
            $this->addScore('article', 25, 'DOM: Reading time indicator found');
        }

        // 5. Article element structure
        if ($this->hasArticleStructure()) {
            $this->addScore('article', 25, 'DOM: <article> element or article-like structure');
        }

        // 6. Comments section
        if ($this->hasCommentsSection()) {
            $this->addScore('article', 20, 'DOM: Comments section found');
        }

        // 7. Social sharing buttons
        if ($this->hasSocialSharing()) {
            $this->addScore('article', 15, 'DOM: Social sharing buttons found');
        }

        // 8. H1 matches title
        if ($this->h1MatchesTitle()) {
            $this->addScore('article', 15, 'DOM: H1 closely matches page title');
        }
    }

    /**
     * Analyze text density
     */
    private function analyzeTextDensity() {
        $bodyText = $this->getBodyText();
        $wordCount = str_word_count($bodyText);

        // Count paragraphs with substantial content
        $paragraphs = $this->xpath->query('//p');
        $substantialParagraphs = 0;

        if ($paragraphs) {
            foreach ($paragraphs as $p) {
                $pText = trim($p->textContent);
                if (str_word_count($pText) >= 20) {
                    $substantialParagraphs++;
                }
            }
        }

        return [
            'word_count' => $wordCount,
            'substantial_paragraphs' => $substantialParagraphs
        ];
    }

    /**
     * Get body text content
     */
    private function getBodyText() {
        $body = $this->dom->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }

        // Clone and remove script/style
        $bodyClone = $body->cloneNode(true);
        $tempDoc = new DOMDocument();
        $tempDoc->appendChild($tempDoc->importNode($bodyClone, true));
        $tempXpath = new DOMXPath($tempDoc);

        $scripts = $tempXpath->query('//script | //style | //noscript | //nav | //header | //footer');
        foreach ($scripts as $script) {
            if ($script->parentNode) {
                $script->parentNode->removeChild($script);
            }
        }

        return $tempDoc->textContent;
    }

    /**
     * Check for author attribution
     */
    private function hasAuthorAttribution() {
        $patterns = [
            '//*[@itemprop="author"]',
            '//*[@rel="author"]',
            '//*[contains(@class, "author")]',
            '//*[contains(@class, "byline")]',
            '//*[contains(@class, "writer")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        // Check for "By [Name]" pattern
        if (preg_match('/\b(by|written by|author)\s*[:\s]?\s*[A-Z][a-z]+/i', $this->html)) {
            return true;
        }

        return false;
    }

    /**
     * Check for date stamps
     */
    private function hasDateStamps() {
        // Check for time element with datetime
        $timeNodes = $this->xpath->query('//time[@datetime]');
        if ($timeNodes && $timeNodes->length > 0) {
            return true;
        }

        // Check for itemprop dates
        $dateProps = ['//*[@itemprop="datePublished"]', '//*[@itemprop="dateModified"]'];
        foreach ($dateProps as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        // Check for date-related classes
        $dateClasses = [
            '//*[contains(@class, "publish")]',
            '//*[contains(@class, "post-date")]',
            '//*[contains(@class, "entry-date")]',
            '//*[contains(@class, "article-date")]'
        ];

        foreach ($dateClasses as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for reading time indicator
     */
    private function hasReadingTime() {
        if (preg_match('/\d+\s*(min|minute)s?\s*(read|reading)/i', $this->html)) {
            return true;
        }

        $nodes = $this->xpath->query('//*[contains(@class, "reading-time") or contains(@class, "read-time")]');
        return $nodes && $nodes->length > 0;
    }

    /**
     * Check for article structure
     */
    private function hasArticleStructure() {
        // Check for <article> element
        $articleNodes = $this->xpath->query('//article');
        if ($articleNodes && $articleNodes->length === 1) {
            return true;
        }

        // Check for article-like containers
        $patterns = [
            '//*[contains(@class, "article-content")]',
            '//*[contains(@class, "post-content")]',
            '//*[contains(@class, "entry-content")]',
            '//main[contains(@class, "article")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for comments section
     */
    private function hasCommentsSection() {
        $patterns = [
            '//*[contains(@id, "comment")]',
            '//*[contains(@class, "comment")]',
            '//*[@id="disqus_thread"]',
            '//*[contains(@class, "fb-comments")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for social sharing buttons
     */
    private function hasSocialSharing() {
        $patterns = [
            '//*[contains(@class, "share")]',
            '//*[contains(@class, "social-share")]',
            '//*[contains(@class, "sharing")]',
            '//*[contains(@class, "addtoany")]',
            '//*[contains(@class, "sharethis")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if H1 matches page title
     */
    private function h1MatchesTitle() {
        $titleNode = $this->xpath->query('//title')->item(0);
        $h1Node = $this->xpath->query('//h1')->item(0);

        if (!$titleNode || !$h1Node) {
            return false;
        }

        $title = strtolower(trim($titleNode->textContent));
        $h1 = strtolower(trim($h1Node->textContent));

        // Check if H1 is substantially contained in title
        if (strlen($h1) > 10 && strpos($title, $h1) !== false) {
            return true;
        }

        // Check for high similarity
        similar_text($title, $h1, $percent);
        return $percent >= 60;
    }

    /**
     * Analyze category/collection signals
     */
    private function analyzeCategorySignals() {
        // 1. Grid pattern detection (repeating product cards)
        // BUT: Only count this heavily if we DON'T already have strong single-product signals
        // Product pages often have "related products" grids which shouldn't override main product signals
        $productGridInfo = $this->detectProductGrid();

        // Check if we already have strong product signals from metadata phase
        $hasProductMetadata = $this->scores['product'] >= 50;

        if ($productGridInfo['product_cards'] >= 4) {
            if ($hasProductMetadata) {
                // Reduced weight - likely a "related products" section on a product page
                $this->addScore('category', 15, "DOM: {$productGridInfo['product_cards']} product cards (reduced - has product metadata)");
            } else {
                // Full weight - this looks like a real category/collection page
                $this->addScore('category', 50, "DOM: {$productGridInfo['product_cards']} product cards in grid");
                $this->addScore('product', -30, "DOM: Multiple product cards suggest listing");
            }
        }

        // 2. Filter sidebar - strong category indicator, but reduce if product metadata exists
        if ($this->hasFilterSidebar()) {
            if ($hasProductMetadata) {
                $this->addScore('category', 15, 'DOM: Filter sidebar (reduced - has product metadata)');
            } else {
                $this->addScore('category', 40, 'DOM: Filter sidebar detected');
                $this->addScore('product', -20, 'DOM: Filter sidebar (not single product)');
            }
        }

        // 3. Pagination - very strong category indicator
        if ($this->hasPagination()) {
            $this->addScore('category', 35, 'DOM: Pagination detected');
            if (!$hasProductMetadata) {
                $this->addScore('product', -20, 'DOM: Pagination (not single product)');
            }
        }

        // 4. Product listing CSS classes
        if ($this->hasListingClasses()) {
            if ($hasProductMetadata) {
                $this->addScore('category', 10, 'DOM: Listing CSS (reduced - has product metadata)');
            } else {
                $this->addScore('category', 30, 'DOM: Product listing CSS classes');
            }
        }

        // 5. "Showing X of Y" or "X products" text - strong category indicator
        if ($this->hasProductCountText()) {
            $this->addScore('category', 25, 'DOM: Product count text found');
        }

        // 6. Sort/Order dropdown - strong category indicator
        if ($this->hasSortDropdown()) {
            $this->addScore('category', 25, 'DOM: Sort/order dropdown found');
        }
    }

    /**
     * Detect product grid pattern
     */
    private function detectProductGrid() {
        $result = ['product_cards' => 0];

        // Look for common product card containers
        $patterns = [
            '//li[contains(@class, "product")]',
            '//*[contains(@class, "product-card")]',
            '//*[contains(@class, "product-item")]',
            '//*[contains(@class, "product-grid-item")]',
            '//*[contains(@class, "woocommerce-LoopProduct")]',
            '//*[contains(@class, "grid-item")]',
            '//*[contains(@class, "grid__item")]',
            '//*[contains(@class, "collection-item")]',
            '//*[contains(@class, "category-item")]',
            '//*[contains(@class, "item") and ancestor::*[contains(@class, "grid")]]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                $result['product_cards'] = max($result['product_cards'], $nodes->length);
            }
        }

        // FALLBACK: Count repeating elements that contain prices AND links
        // This catches sites that don't use standard CSS classes
        if ($result['product_cards'] < 4) {
            // Count elements that have both a price and a link (likely product cards)
            $priceContainers = $this->xpath->query('//*[contains(@class, "price") or .//span[contains(text(), "$")]]');
            $priceParentCount = 0;
            $seenParents = [];

            if ($priceContainers) {
                foreach ($priceContainers as $priceEl) {
                    // Walk up to find a containing element that also has links
                    $parent = $priceEl->parentNode;
                    $depth = 0;
                    while ($parent && $depth < 5) {
                        $parentId = spl_object_id($parent);
                        if (!isset($seenParents[$parentId])) {
                            // Check if parent has internal links
                            $links = $this->xpath->query('.//a[@href]', $parent);
                            if ($links && $links->length > 0) {
                                $seenParents[$parentId] = true;
                                $priceParentCount++;
                                break;
                            }
                        }
                        $parent = $parent->parentNode;
                        $depth++;
                    }
                }
            }

            if ($priceParentCount >= 4) {
                $result['product_cards'] = max($result['product_cards'], $priceParentCount);
            }
        }

        return $result;
    }

    /**
     * Check for filter sidebar
     */
    private function hasFilterSidebar() {
        // Look for filter-related elements
        $patterns = [
            '//*[contains(@class, "filter")]',
            '//*[contains(@id, "filter")]',
            '//*[contains(@class, "facet")]',
            '//aside[.//input[@type="checkbox"]]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                // Verify it has filter-like content (checkboxes for Size, Color, etc.)
                foreach ($nodes as $node) {
                    $text = strtolower($node->textContent);
                    if (preg_match('/\b(size|color|brand|price|category|filter by)\b/', $text)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Check for pagination
     */
    private function hasPagination() {
        $patterns = [
            '//*[contains(@class, "pagination")]',
            '//*[contains(@class, "pager")]',
            '//*[contains(@class, "page-numbers")]',
            '//nav[@aria-label="Pagination"]',
            '//a[text()="Next" or text()="Previous" or text()="»" or text()="«"]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for listing CSS classes
     */
    private function hasListingClasses() {
        $patterns = [
            '//*[contains(@class, "products-grid")]',
            '//*[contains(@class, "product-list")]',
            '//*[contains(@class, "product-listing")]',
            '//*[contains(@class, "category-products")]',
            '//ul[contains(@class, "products")]',
            '//*[contains(@class, "collection-products")]',
            '//*[contains(@class, "archive-products")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for product count text
     */
    private function hasProductCountText() {
        // "Showing 1-12 of 50 products", "24 items", etc.
        if (preg_match('/showing\s+\d+\s*[-–]\s*\d+\s*(of|out of)\s*\d+/i', $this->html)) {
            return true;
        }

        if (preg_match('/\d+\s*(products?|items?|results?)\s*(found)?/i', $this->html)) {
            return true;
        }

        return false;
    }

    /**
     * Check for sort dropdown
     */
    private function hasSortDropdown() {
        $patterns = [
            '//select[contains(@name, "sort") or contains(@id, "sort") or contains(@class, "sort")]',
            '//*[contains(@class, "orderby")]',
            '//select[contains(@name, "orderby")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes && $nodes->length > 0) {
                return true;
            }
        }

        // Check for sort text
        if (preg_match('/\b(sort by|order by|sort:)\b/i', $this->html)) {
            return true;
        }

        return false;
    }

    /**
     * Phase 3: URL Pattern Analysis
     */
    private function analyzeURLPatterns() {
        if (empty($this->url)) {
            return;
        }

        $path = strtolower(parse_url($this->url, PHP_URL_PATH) ?? '');
        $pathSegments = array_filter(explode('/', trim($path, '/')));
        $pathDepth = count($pathSegments);
        $lastSegment = end($pathSegments) ?: '';

        // INFO PAGE DETECTION - These are NOT categories or products!
        // URLs like /pages/about, /pages/contact, /about-us, /careers, etc.
        $infoPagePatterns = [
            '/about', '/about-us', '/about_us',
            '/contact', '/contact-us', '/contact_us',
            '/careers', '/jobs', '/work-with-us',
            '/team', '/our-team', '/our-story', '/our-mission',
            '/faq', '/faqs', '/help', '/support',
            '/terms', '/terms-of-service', '/tos',
            '/privacy', '/privacy-policy',
            '/shipping', '/shipping-policy', '/delivery',
            '/returns', '/return-policy', '/refund',
            '/sustainability', '/dei', '/diversity',
            '/press', '/media', '/newsroom',
            '/investors', '/investor-relations',
            '/affiliates', '/affiliate', '/partners',
            '/wholesale', '/bulk', '/b2b',
            '/rewards', '/loyalty', '/referral',
            '/gift-card', '/giftcard', '/gift-cards',
            '/email-signup', '/newsletter', '/subscribe',
            '/redeem', '/promo', '/coupon',
            '/size-guide', '/sizing', '/fit-guide',
            '/store-locator', '/locations', '/stores'
        ];

        $isInfoPage = false;
        foreach ($infoPagePatterns as $pattern) {
            if (strpos($path, $pattern) !== false) {
                $isInfoPage = true;
                // Strongly penalize category score for info pages
                $this->addScore('category', -50, "URL: Info page pattern \"{$pattern}\" (not a category)");
                $this->addScore('article', 20, "URL: Info page pattern \"{$pattern}\"");
                break;
            }
        }

        // Also check for /pages/ prefix (common in Shopify)
        if (strpos($path, '/pages/') !== false && !$isInfoPage) {
            $pageSlug = preg_replace('#.*/pages/([^/]+).*#', '$1', $path);
            // Check if the page slug contains info keywords
            $infoKeywords = ['about', 'contact', 'faq', 'help', 'terms', 'privacy', 'shipping', 'return', 'career', 'team', 'story', 'sustainability'];
            foreach ($infoKeywords as $keyword) {
                if (strpos($pageSlug, $keyword) !== false) {
                    $isInfoPage = true;
                    $this->addScore('category', -50, "URL: /pages/{$pageSlug} is an info page (not a category)");
                    $this->addScore('article', 20, "URL: /pages/{$pageSlug} info page");
                    break;
                }
            }
        }

        // Product URL patterns
        $productPatterns = ['/product/', '/products/', '/item/', '/p/', '/dp/', '/shop/', '/foods/'];
        foreach ($productPatterns as $pattern) {
            if (strpos($path, $pattern) !== false) {
                // Check if it's deep enough to be a product (not just /shop/)
                if ($pathDepth >= 2 || $pattern !== '/shop/') {
                    $this->addScore('product', 20, "URL: Contains \"{$pattern}\"");
                    break;
                }
            }
        }

        // Special short product URL patterns: /s/product-name (Beautylish style)
        // These are almost always product pages when they have a brand-product pattern
        if (preg_match('#^/s/[a-zA-Z0-9][a-zA-Z0-9_-]{5,}#', $path)) {
            // Higher score if it looks like "brand-product-name" pattern (has multiple hyphens)
            $hyphenCount = substr_count($path, '-');
            if ($hyphenCount >= 2) {
                // Very likely a product: /s/brand-name-product-description
                $this->addScore('product', 75, "URL: Short product path /s/brand-product-name");
            } else {
                $this->addScore('product', 50, "URL: Short product path /s/...");
            }
        }

        // Article URL patterns
        $articlePatterns = ['/blog/', '/news/', '/article/', '/post/', '/posts/'];
        foreach ($articlePatterns as $pattern) {
            if (strpos($path, $pattern) !== false) {
                $this->addScore('article', 25, "URL: Contains \"{$pattern}\"");
                break;
            }
        }

        // Date-based URL (strongly suggests article)
        if (preg_match('#/\d{4}/\d{2}(/\d{2})?/#', $path)) {
            $this->addScore('article', 35, 'URL: Date-based structure (YYYY/MM)');
        }

        // Category URL patterns - but NOT if it's an info page
        if (!$isInfoPage) {
            $categoryPatterns = ['/category/', '/categories/', '/collection/', '/collections/', '/browse/', '/catalog/'];
            foreach ($categoryPatterns as $pattern) {
                if (strpos($path, $pattern) !== false) {
                    $this->addScore('category', 40, "URL: Contains \"{$pattern}\"");
                    break;
                }
            }
        }

        // Path depth analysis
        if ($pathDepth >= 3) {
            // Deep URLs like /shop/category/product-name are likely products
            $this->addScore('product', 15, "URL: Deep path ({$pathDepth} segments)");
        } elseif ($pathDepth <= 2) {
            // Shallow URLs are more likely categories
            // Analyze the last segment
            if ($lastSegment) {
                // Products often have numbers (SKU, model)
                if (preg_match('/\d/', $lastSegment)) {
                    $this->addScore('product', 15, 'URL: Last segment contains numbers');
                }

                // Categories often end in plural 's' without numbers
                if (preg_match('/s$/', $lastSegment) && !preg_match('/\d/', $lastSegment)) {
                    $hyphenCount = substr_count($lastSegment, '-');
                    if ($hyphenCount <= 1) {
                        $this->addScore('category', 20, 'URL: Last segment is short plural (likely category)');
                    }
                }

                // Long descriptive slugs suggest products
                $hyphenCount = substr_count($lastSegment, '-');
                if ($hyphenCount >= 4) {
                    $this->addScore('product', 15, 'URL: Long descriptive slug (likely product)');
                }
            }
        }

        // SKU-like ending
        if (preg_match('/-\d{4,}(\.html?)?$/', $path) || preg_match('/[a-z]{2,3}\d{4,}(\.html?)?$/i', $path)) {
            $this->addScore('product', 25, 'URL: SKU-like pattern at end');
        }
    }

    /**
     * Phase 4: Collection vs Product Disambiguation
     */
    private function disambiguateCollectionVsProduct() {
        // Check if we already have strong product signals (Add to Cart, Product schema, etc.)
        // If so, be much less aggressive about adding category points
        // Use a lower threshold since product signals are strong indicators
        $hasStrongProductSignal = $this->scores['product'] >= 40;

        // Very strong product signal (JSON-LD Product schema gives 100)
        $hasVeryStrongProductSignal = $this->scores['product'] >= 80;

        // Count distinct internal links (more links = likely a listing page)
        $internalLinkCount = $this->countInternalContentLinks();

        // Only apply link-based disambiguation if no strong product signal
        // Skip entirely if we have very strong product signal
        if (!$hasVeryStrongProductSignal && !$hasStrongProductSignal) {
            if ($internalLinkCount >= 15) {
                $this->addScore('category', 30, "Disambiguation: {$internalLinkCount} internal content links (listing)");
                $this->addScore('product', -15, "Disambiguation: Many internal links");
            } elseif ($internalLinkCount >= 10) {
                $this->addScore('category', 20, "Disambiguation: {$internalLinkCount} internal content links");
            }
        }

        // Count images - many similar-sized images suggest a grid/listing
        // But product pages often have galleries, so only penalize very high counts
        // Skip if we have very strong product signal
        $imageInfo = $this->analyzeImagePattern();
        if (!$hasVeryStrongProductSignal && !$hasStrongProductSignal && $imageInfo['grid_images'] >= 8) {
            $this->addScore('category', 25, "Disambiguation: {$imageInfo['grid_images']} grid-like images");
            $this->addScore('product', -10, "Disambiguation: Multiple grid images");
        }

        // Only use tiebreakers if scores are very close AND no strong product signal
        // Skip entirely if product is clearly winning
        if (!$hasVeryStrongProductSignal && !$hasStrongProductSignal && abs($this->scores['product'] - $this->scores['category']) < 20) {
            // The "ultimate" test: count distinct product links
            $productLinks = $this->countDistinctProductLinks();

            if ($productLinks >= 6) {
                $this->addScore('category', 30, "Disambiguation: {$productLinks} distinct product links");
                $this->addScore('product', -20, "Disambiguation: Too many product links for single product");
            } elseif ($productLinks <= 1) {
                $this->addScore('product', 15, "Disambiguation: Few/no outbound product links");
            }

            // Check for "View Details" or "Shop Now" type links (category page pattern)
            $viewDetailsCount = $this->countViewDetailsLinks();
            if ($viewDetailsCount >= 4) {
                $this->addScore('category', 20, "Disambiguation: {$viewDetailsCount} 'View/Shop' links");
            }
        }
    }

    /**
     * Count internal content links (not nav, footer, etc.)
     */
    private function countInternalContentLinks() {
        $baseUrl = parse_url($this->url);
        $baseDomain = $baseUrl['host'] ?? '';
        $seenUrls = [];
        $count = 0;

        // Get links from main content area, excluding nav/header/footer
        $links = $this->xpath->query('//main//a[@href] | //article//a[@href] | //*[contains(@class, "content")]//a[@href] | //body//a[@href]');

        if (!$links) return 0;

        foreach ($links as $link) {
            $href = $link->getAttribute('href');
            if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') continue;
            if (isset($seenUrls[$href])) continue;

            // Check if internal
            $parsedHref = parse_url($href);
            $hrefHost = $parsedHref['host'] ?? $baseDomain;
            if ($hrefHost !== $baseDomain && !empty($parsedHref['host'])) continue;

            $path = strtolower($parsedHref['path'] ?? '');

            // Skip non-content paths
            if (preg_match('#^/(cart|checkout|account|login|search|page/\d|#)#i', $path)) continue;
            if (empty($path) || $path === '/') continue;

            // Must have meaningful path depth
            $segments = array_filter(explode('/', trim($path, '/')));
            if (count($segments) < 1) continue;

            $seenUrls[$href] = true;
            $count++;
        }

        return $count;
    }

    /**
     * Analyze image patterns to detect grid layouts
     */
    private function analyzeImagePattern() {
        $result = ['grid_images' => 0];

        // Look for images inside links (clickable product images)
        $linkedImages = $this->xpath->query('//a//img[@src]');
        if ($linkedImages) {
            $result['grid_images'] = $linkedImages->length;
        }

        return $result;
    }

    /**
     * Count "View Details" / "Shop Now" type links
     */
    private function countViewDetailsLinks() {
        $count = 0;
        $patterns = [
            '//a[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "view")]',
            '//a[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "shop now")]',
            '//a[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "details")]',
            '//a[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "learn more")]'
        ];

        foreach ($patterns as $pattern) {
            $nodes = $this->xpath->query($pattern);
            if ($nodes) {
                $count += $nodes->length;
            }
        }

        return $count;
    }

    /**
     * Count distinct product links on the page
     */
    private function countDistinctProductLinks() {
        $productUrls = [];

        // Look for links that appear to go to product pages
        $links = $this->xpath->query('//a[@href]');

        if (!$links) {
            return 0;
        }

        $baseUrl = parse_url($this->url);
        $baseDomain = $baseUrl['host'] ?? '';

        foreach ($links as $link) {
            $href = $link->getAttribute('href');

            // Skip empty, javascript, anchors
            if (empty($href) || strpos($href, 'javascript:') === 0 || $href === '#') {
                continue;
            }

            // Check if it looks like a product URL
            $hrefLower = strtolower($href);
            if (preg_match('#/(product|item|p)/[^/]+#', $hrefLower) ||
                preg_match('#/shop/[^/]+/[^/]+#', $hrefLower)) {
                $productUrls[$href] = true;
            }
        }

        return count($productUrls);
    }

    /**
     * Add score with signal logging
     */
    private function addScore($type, $points, $reason) {
        $this->scores[$type] += $points;
        $this->signals[] = [
            'type' => $type,
            'points' => $points,
            'reason' => $reason
        ];
    }

    /**
     * Determine final classification
     */
    private function determineClassification() {
        $productScore = $this->scores['product'];
        $articleScore = $this->scores['article'];
        $categoryScore = $this->scores['category'];

        // Find highest score
        $maxScore = max($productScore, $articleScore, $categoryScore);
        $type = 'other';
        $confidence = 0;

        if ($maxScore >= self::CLASSIFICATION_THRESHOLD) {
            // Simply pick the highest score - the signals should already be weighted appropriately
            // Strong product signals (Add to Cart, Product schema) should already dominate
            if ($productScore === $maxScore) {
                $type = 'product';
                $confidence = min(100, $productScore);
            } elseif ($categoryScore === $maxScore) {
                $type = 'category';
                $confidence = min(100, $categoryScore);
            } elseif ($articleScore === $maxScore) {
                $type = 'article';
                $confidence = min(100, $articleScore);
            }
        } else {
            // Below threshold - classify as "other" but report highest
            if ($maxScore > 0) {
                $confidence = $maxScore;
            }
        }

        return [
            'type' => $type,
            'confidence' => $confidence,
            'scores' => $this->scores,
            'signals' => $this->signals,
            'threshold' => self::CLASSIFICATION_THRESHOLD
        ];
    }

    /**
     * Quick check: Is this a valid product page?
     */
    public function isProductPage() {
        $result = $this->classify();
        return $result['type'] === 'product' && $result['confidence'] >= self::CLASSIFICATION_THRESHOLD;
    }

    /**
     * Quick check: Is this a valid article page?
     */
    public function isArticlePage() {
        $result = $this->classify();
        return $result['type'] === 'article' && $result['confidence'] >= self::CLASSIFICATION_THRESHOLD;
    }

    /**
     * Quick check: Is this a category/collection page?
     */
    public function isCategoryPage() {
        $result = $this->classify();
        return $result['type'] === 'category' && $result['confidence'] >= self::CLASSIFICATION_THRESHOLD;
    }
}
