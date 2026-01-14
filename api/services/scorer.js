/**
 * Scoring engine that combines EXIF analysis and AI vision analysis
 * to produce a final stock probability score
 */
class ImageScorer {
  /**
   * Calculate final score combining all analysis sources
   * @param {object} exifAnalysis - Results from ExifAnalyzer
   * @param {object} visionAnalysis - Results from AI vision (Claude/OpenAI)
   */
  calculateFinalScore(exifAnalysis, visionAnalysis) {
    const scores = {
      exif: this.normalizeExifScore(exifAnalysis),
      vision: this.normalizeVisionScore(visionAnalysis)
    };

    // Weight the scores
    // Vision analysis is more reliable, so weight it higher
    const weights = {
      exif: 0.25,
      vision: 0.75
    };

    // If vision analysis failed, rely entirely on EXIF
    if (!visionAnalysis?.success) {
      weights.exif = 1.0;
      weights.vision = 0;
    }

    // If EXIF analysis failed/empty, rely entirely on vision
    if (!exifAnalysis || exifAnalysis.stockScore === 0) {
      weights.exif = 0;
      weights.vision = 1.0;
    }

    // Calculate weighted average
    const finalScore = Math.round(
      (scores.exif * weights.exif) + (scores.vision * weights.vision)
    );

    return {
      finalScore: finalScore,
      verdict: this.getVerdict(finalScore),
      confidence: this.calculateConfidence(scores, visionAnalysis),
      breakdown: {
        exifScore: scores.exif,
        exifWeight: weights.exif,
        visionScore: scores.vision,
        visionWeight: weights.vision
      },
      summary: this.generateSummary(finalScore, exifAnalysis, visionAnalysis)
    };
  }

  /**
   * Normalize EXIF score to 0-100
   */
  normalizeExifScore(exifAnalysis) {
    if (!exifAnalysis) return 0;
    return exifAnalysis.stockScore || 0;
  }

  /**
   * Normalize vision analysis score to 0-100
   */
  normalizeVisionScore(visionAnalysis) {
    if (!visionAnalysis?.success) return 0;

    const analysis = visionAnalysis.analysis;
    if (!analysis) return 50;

    // Use the AI's stockProbability if available
    if (typeof analysis.stockProbability === 'number') {
      return analysis.stockProbability;
    }

    // Fallback: derive from verdict
    switch (analysis.verdict) {
      case 'STOCK':
        return analysis.confidence || 75;
      case 'CUSTOM':
        return 100 - (analysis.confidence || 75);
      default:
        return 50;
    }
  }

  /**
   * Determine verdict based on final score
   */
  getVerdict(score) {
    if (score >= 70) return 'LIKELY_STOCK';
    if (score >= 40) return 'UNCERTAIN';
    return 'LIKELY_CUSTOM';
  }

  /**
   * Calculate overall confidence in the assessment
   */
  calculateConfidence(scores, visionAnalysis) {
    // Base confidence on how much data we have
    let confidence = 50;

    // If we have vision analysis, boost confidence
    if (visionAnalysis?.success && visionAnalysis.analysis) {
      confidence = visionAnalysis.analysis.confidence || 70;
    }

    // If EXIF strongly agrees with vision, boost confidence
    if (scores.exif > 0 && scores.vision > 0) {
      const agreement = 100 - Math.abs(scores.exif - scores.vision);
      confidence = Math.round((confidence + agreement) / 2);
    }

    return Math.min(confidence, 100);
  }

  /**
   * Generate human-readable summary
   */
  generateSummary(finalScore, exifAnalysis, visionAnalysis) {
    const parts = [];

    // Overall assessment
    if (finalScore >= 70) {
      parts.push('This image shows strong indicators of being a stock photo.');
    } else if (finalScore >= 40) {
      parts.push('This image has mixed signals - it could be either stock or custom.');
    } else {
      parts.push('This image appears to be custom or original content.');
    }

    // EXIF findings
    if (exifAnalysis?.stockIndicators?.length > 0) {
      const highConfidence = exifAnalysis.stockIndicators.filter(i => i.confidence === 'high');
      if (highConfidence.length > 0) {
        parts.push(`Metadata analysis found strong stock indicators: ${highConfidence.map(i => i.type).join(', ')}.`);
      }
    }

    // Vision findings
    if (visionAnalysis?.success && visionAnalysis.analysis) {
      const analysis = visionAnalysis.analysis;
      if (analysis.stockIndicators?.length > 0) {
        parts.push(`Visual analysis detected: ${analysis.stockIndicators.slice(0, 3).join(', ')}.`);
      }
      if (analysis.authenticityIndicators?.length > 0) {
        parts.push(`Authenticity markers: ${analysis.authenticityIndicators.slice(0, 3).join(', ')}.`);
      }
    }

    return parts.join(' ');
  }

  /**
   * Combine multiple AI provider results
   */
  combineVisionResults(claudeResult, openaiResult) {
    // If only one succeeded, use that
    if (!claudeResult?.success && openaiResult?.success) {
      return openaiResult;
    }
    if (claudeResult?.success && !openaiResult?.success) {
      return claudeResult;
    }
    if (!claudeResult?.success && !openaiResult?.success) {
      return { success: false, error: 'Both vision providers failed' };
    }

    // Both succeeded - combine their analyses
    const claudeScore = this.normalizeVisionScore(claudeResult);
    const openaiScore = this.normalizeVisionScore(openaiResult);

    // Average the scores
    const combinedScore = Math.round((claudeScore + openaiScore) / 2);

    // Combine indicators
    const stockIndicators = [
      ...(claudeResult.analysis?.stockIndicators || []),
      ...(openaiResult.analysis?.stockIndicators || [])
    ].filter((v, i, a) => a.indexOf(v) === i); // Remove duplicates

    const authenticityIndicators = [
      ...(claudeResult.analysis?.authenticityIndicators || []),
      ...(openaiResult.analysis?.authenticityIndicators || [])
    ].filter((v, i, a) => a.indexOf(v) === i);

    // Determine combined verdict
    let verdict = 'UNCERTAIN';
    if (claudeResult.analysis?.verdict === openaiResult.analysis?.verdict) {
      verdict = claudeResult.analysis.verdict;
    } else if (combinedScore >= 60) {
      verdict = 'STOCK';
    } else if (combinedScore <= 40) {
      verdict = 'CUSTOM';
    }

    // Combined confidence (higher if they agree)
    const agreement = 100 - Math.abs(claudeScore - openaiScore);
    const baseConfidence = (
      (claudeResult.analysis?.confidence || 50) +
      (openaiResult.analysis?.confidence || 50)
    ) / 2;
    const confidence = Math.round((baseConfidence + agreement) / 2);

    return {
      success: true,
      provider: 'combined',
      analysis: {
        verdict,
        confidence,
        stockProbability: combinedScore,
        stockIndicators,
        authenticityIndicators,
        reasoning: `Claude: ${claudeResult.analysis?.reasoning || 'N/A'}\n\nOpenAI: ${openaiResult.analysis?.reasoning || 'N/A'}`,
        providerScores: {
          claude: claudeScore,
          openai: openaiScore
        }
      },
      providers: {
        claude: claudeResult,
        openai: openaiResult
      }
    };
  }
}

/**
 * Calculate aggregate statistics for all images in an article
 */
function calculateArticleStats(imageResults) {
  if (!imageResults || imageResults.length === 0) {
    return {
      totalImages: 0,
      analyzedImages: 0,
      averageStockScore: 0,
      stockCount: 0,
      customCount: 0,
      uncertainCount: 0,
      overallVerdict: 'NO_IMAGES'
    };
  }

  const analyzed = imageResults.filter(r => r.scoring);
  const scores = analyzed.map(r => r.scoring.finalScore);

  const stockCount = analyzed.filter(r => r.scoring.verdict === 'LIKELY_STOCK').length;
  const customCount = analyzed.filter(r => r.scoring.verdict === 'LIKELY_CUSTOM').length;
  const uncertainCount = analyzed.filter(r => r.scoring.verdict === 'UNCERTAIN').length;

  const averageScore = scores.length > 0
    ? Math.round(scores.reduce((a, b) => a + b, 0) / scores.length)
    : 0;

  let overallVerdict;
  if (stockCount > customCount && stockCount > uncertainCount) {
    overallVerdict = 'MOSTLY_STOCK';
  } else if (customCount > stockCount && customCount > uncertainCount) {
    overallVerdict = 'MOSTLY_CUSTOM';
  } else {
    overallVerdict = 'MIXED';
  }

  return {
    totalImages: imageResults.length,
    analyzedImages: analyzed.length,
    averageStockScore: averageScore,
    stockCount,
    customCount,
    uncertainCount,
    overallVerdict,
    stockPercentage: analyzed.length > 0
      ? Math.round((stockCount / analyzed.length) * 100)
      : 0
  };
}

module.exports = { ImageScorer, calculateArticleStats };
