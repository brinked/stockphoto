const express = require('express');
const router = express.Router();

const { ArticleScraper, downloadImage } = require('../services/scraper');
const { ExifAnalyzer } = require('../services/exifAnalyzer');
const { ClaudeVisionAnalyzer } = require('../services/claudeVision');
const { OpenAIVisionAnalyzer } = require('../services/openaiVision');
const { ImageScorer, calculateArticleStats } = require('../services/scorer');

/**
 * POST /api/analyze
 * Analyze an article URL for stock photos
 *
 * Request body:
 * {
 *   "url": "https://example.com/article",
 *   "provider": "claude" | "openai" | "both",
 *   "maxImages": 10 (optional, default 10)
 * }
 */
router.post('/analyze', async (req, res) => {
  try {
    const { url, provider = 'claude', maxImages = 10 } = req.body;

    if (!url) {
      return res.status(400).json({ error: 'URL is required' });
    }

    // Validate URL
    try {
      new URL(url);
    } catch (e) {
      return res.status(400).json({ error: 'Invalid URL format' });
    }

    // Validate provider
    const validProviders = ['claude', 'openai', 'both'];
    if (!validProviders.includes(provider)) {
      return res.status(400).json({
        error: `Invalid provider. Must be one of: ${validProviders.join(', ')}`
      });
    }

    // Check API keys
    if ((provider === 'claude' || provider === 'both') && !process.env.ANTHROPIC_API_KEY) {
      return res.status(500).json({ error: 'Anthropic API key not configured' });
    }
    if ((provider === 'openai' || provider === 'both') && !process.env.OPENAI_API_KEY) {
      return res.status(500).json({ error: 'OpenAI API key not configured' });
    }

    console.log(`Analyzing article: ${url} with provider: ${provider}`);

    // Step 1: Scrape the article
    const scraper = new ArticleScraper(url);
    const scrapeResult = await scraper.scrape();

    if (!scrapeResult.success) {
      return res.status(400).json({
        error: 'Failed to scrape article',
        details: scrapeResult.error
      });
    }

    if (scrapeResult.images.length === 0) {
      return res.json({
        success: true,
        url: url,
        article: scrapeResult.article,
        images: [],
        stats: calculateArticleStats([]),
        message: 'No images found in article'
      });
    }

    // Limit images to analyze
    const imagesToAnalyze = scrapeResult.images.slice(0, maxImages);
    console.log(`Found ${scrapeResult.images.length} images, analyzing ${imagesToAnalyze.length}`);

    // Step 2: Analyze each image
    const scorer = new ImageScorer();
    const claudeAnalyzer = (provider === 'claude' || provider === 'both')
      ? new ClaudeVisionAnalyzer() : null;
    const openaiAnalyzer = (provider === 'openai' || provider === 'both')
      ? new OpenAIVisionAnalyzer() : null;

    const imageResults = [];

    for (const image of imagesToAnalyze) {
      console.log(`Analyzing image: ${image.filename}`);

      const imageResult = {
        id: image.id,
        url: image.url,
        filename: image.filename,
        alt: image.alt,
        context: image.context
      };

      try {
        // Download the image
        const downloadResult = await downloadImage(image.url);

        if (!downloadResult.success) {
          imageResult.error = `Failed to download: ${downloadResult.error}`;
          imageResults.push(imageResult);
          continue;
        }

        // EXIF Analysis
        const exifAnalyzer = new ExifAnalyzer(downloadResult.buffer, image.filename);
        const exifResult = await exifAnalyzer.analyze();
        imageResult.exif = exifResult;

        // Vision Analysis
        const context = {
          filename: image.filename,
          alt: image.alt,
          caption: image.context
        };

        let visionResult;

        if (provider === 'both') {
          // Run both providers and combine
          const [claudeResult, openaiResult] = await Promise.all([
            claudeAnalyzer.analyzeImage(downloadResult.buffer, downloadResult.contentType, context),
            openaiAnalyzer.analyzeImage(downloadResult.buffer, downloadResult.contentType, context)
          ]);

          visionResult = scorer.combineVisionResults(claudeResult, openaiResult);
          imageResult.vision = visionResult;
        } else if (provider === 'claude') {
          visionResult = await claudeAnalyzer.analyzeImage(
            downloadResult.buffer, downloadResult.contentType, context
          );
          imageResult.vision = visionResult;
        } else {
          visionResult = await openaiAnalyzer.analyzeImage(
            downloadResult.buffer, downloadResult.contentType, context
          );
          imageResult.vision = visionResult;
        }

        // Calculate final score
        imageResult.scoring = scorer.calculateFinalScore(exifResult, visionResult);

      } catch (error) {
        imageResult.error = error.message;
      }

      imageResults.push(imageResult);
    }

    // Calculate aggregate stats
    const stats = calculateArticleStats(imageResults);

    // Build response
    const response = {
      success: true,
      url: url,
      article: scrapeResult.article,
      provider: provider,
      images: imageResults,
      stats: stats,
      analyzedAt: new Date().toISOString()
    };

    res.json(response);

  } catch (error) {
    console.error('Analysis error:', error);
    res.status(500).json({
      error: 'Analysis failed',
      details: error.message
    });
  }
});

/**
 * POST /api/analyze-image
 * Analyze a single image URL directly
 *
 * Request body:
 * {
 *   "imageUrl": "https://example.com/image.jpg",
 *   "provider": "claude" | "openai" | "both"
 * }
 */
router.post('/analyze-image', async (req, res) => {
  try {
    const { imageUrl, provider = 'claude' } = req.body;

    if (!imageUrl) {
      return res.status(400).json({ error: 'imageUrl is required' });
    }

    // Validate provider
    const validProviders = ['claude', 'openai', 'both'];
    if (!validProviders.includes(provider)) {
      return res.status(400).json({
        error: `Invalid provider. Must be one of: ${validProviders.join(', ')}`
      });
    }

    console.log(`Analyzing single image: ${imageUrl}`);

    // Download image
    const downloadResult = await downloadImage(imageUrl);
    if (!downloadResult.success) {
      return res.status(400).json({
        error: 'Failed to download image',
        details: downloadResult.error
      });
    }

    // Extract filename from URL
    const filename = imageUrl.split('/').pop().split('?')[0] || 'unknown';

    // EXIF Analysis
    const exifAnalyzer = new ExifAnalyzer(downloadResult.buffer, filename);
    const exifResult = await exifAnalyzer.analyze();

    // Vision Analysis
    const scorer = new ImageScorer();
    const context = { filename };

    let visionResult;

    if (provider === 'both') {
      const claudeAnalyzer = new ClaudeVisionAnalyzer();
      const openaiAnalyzer = new OpenAIVisionAnalyzer();

      const [claudeResult, openaiResult] = await Promise.all([
        claudeAnalyzer.analyzeImage(downloadResult.buffer, downloadResult.contentType, context),
        openaiAnalyzer.analyzeImage(downloadResult.buffer, downloadResult.contentType, context)
      ]);

      visionResult = scorer.combineVisionResults(claudeResult, openaiResult);
    } else if (provider === 'claude') {
      const claudeAnalyzer = new ClaudeVisionAnalyzer();
      visionResult = await claudeAnalyzer.analyzeImage(
        downloadResult.buffer, downloadResult.contentType, context
      );
    } else {
      const openaiAnalyzer = new OpenAIVisionAnalyzer();
      visionResult = await openaiAnalyzer.analyzeImage(
        downloadResult.buffer, downloadResult.contentType, context
      );
    }

    // Calculate score
    const scoring = scorer.calculateFinalScore(exifResult, visionResult);

    res.json({
      success: true,
      imageUrl,
      filename,
      provider,
      exif: exifResult,
      vision: visionResult,
      scoring,
      analyzedAt: new Date().toISOString()
    });

  } catch (error) {
    console.error('Image analysis error:', error);
    res.status(500).json({
      error: 'Image analysis failed',
      details: error.message
    });
  }
});

/**
 * GET /api/providers
 * Get available AI providers based on configured API keys
 */
router.get('/providers', (req, res) => {
  const providers = [];

  if (process.env.ANTHROPIC_API_KEY) {
    providers.push({
      id: 'claude',
      name: 'Claude (Anthropic)',
      available: true
    });
  }

  if (process.env.OPENAI_API_KEY) {
    providers.push({
      id: 'openai',
      name: 'GPT-4 Vision (OpenAI)',
      available: true
    });
  }

  if (providers.length === 2) {
    providers.push({
      id: 'both',
      name: 'Both Providers (Combined)',
      available: true
    });
  }

  res.json({
    providers,
    defaultProvider: providers[0]?.id || null
  });
});

module.exports = router;
