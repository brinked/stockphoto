import React from 'react';
import './Report.css';
import ImageCard from './ImageCard';

function Report({ results, onReset }) {
  const { article, images, stats, provider, analyzedAt } = results;

  const getOverallVerdictClass = (verdict) => {
    switch (verdict) {
      case 'MOSTLY_STOCK':
        return 'overall-stock';
      case 'MOSTLY_CUSTOM':
        return 'overall-custom';
      default:
        return 'overall-mixed';
    }
  };

  const getOverallVerdictText = (verdict) => {
    switch (verdict) {
      case 'MOSTLY_STOCK':
        return 'Mostly Stock Images';
      case 'MOSTLY_CUSTOM':
        return 'Mostly Custom Images';
      case 'MIXED':
        return 'Mixed Results';
      case 'NO_IMAGES':
        return 'No Images Found';
      default:
        return verdict;
    }
  };

  return (
    <div className="report">
      {/* Header */}
      <div className="report-header">
        <button onClick={onReset} className="back-btn">
          &larr; Analyze Another
        </button>

        <div className="article-info">
          <h2>{article?.title || 'Article Analysis'}</h2>
          <a href={results.url} target="_blank" rel="noopener noreferrer" className="article-url">
            {results.url}
          </a>
        </div>
      </div>

      {/* Stats Overview */}
      <div className="stats-overview">
        <div className={`overall-verdict ${getOverallVerdictClass(stats.overallVerdict)}`}>
          <span className="verdict-label">Overall Assessment</span>
          <span className="verdict-value">{getOverallVerdictText(stats.overallVerdict)}</span>
        </div>

        <div className="stats-grid">
          <div className="stat-card">
            <span className="stat-value">{stats.totalImages}</span>
            <span className="stat-label">Total Images</span>
          </div>
          <div className="stat-card">
            <span className="stat-value">{stats.analyzedImages}</span>
            <span className="stat-label">Analyzed</span>
          </div>
          <div className="stat-card">
            <span className="stat-value">{stats.averageStockScore}%</span>
            <span className="stat-label">Avg Stock Score</span>
          </div>
          <div className="stat-card stock-stat">
            <span className="stat-value">{stats.stockCount}</span>
            <span className="stat-label">Likely Stock</span>
          </div>
          <div className="stat-card custom-stat">
            <span className="stat-value">{stats.customCount}</span>
            <span className="stat-label">Likely Custom</span>
          </div>
          <div className="stat-card uncertain-stat">
            <span className="stat-value">{stats.uncertainCount}</span>
            <span className="stat-label">Uncertain</span>
          </div>
        </div>

        <div className="analysis-meta">
          <span>Provider: {provider}</span>
          <span>Analyzed: {new Date(analyzedAt).toLocaleString()}</span>
        </div>
      </div>

      {/* Distribution Bar */}
      {stats.analyzedImages > 0 && (
        <div className="distribution-section">
          <h3>Image Distribution</h3>
          <div className="distribution-bar">
            {stats.stockCount > 0 && (
              <div
                className="dist-segment dist-stock"
                style={{ width: `${(stats.stockCount / stats.analyzedImages) * 100}%` }}
                title={`${stats.stockCount} stock images`}
              >
                {Math.round((stats.stockCount / stats.analyzedImages) * 100)}%
              </div>
            )}
            {stats.uncertainCount > 0 && (
              <div
                className="dist-segment dist-uncertain"
                style={{ width: `${(stats.uncertainCount / stats.analyzedImages) * 100}%` }}
                title={`${stats.uncertainCount} uncertain`}
              >
                {Math.round((stats.uncertainCount / stats.analyzedImages) * 100)}%
              </div>
            )}
            {stats.customCount > 0 && (
              <div
                className="dist-segment dist-custom"
                style={{ width: `${(stats.customCount / stats.analyzedImages) * 100}%` }}
                title={`${stats.customCount} custom images`}
              >
                {Math.round((stats.customCount / stats.analyzedImages) * 100)}%
              </div>
            )}
          </div>
          <div className="distribution-legend">
            <span className="legend-item"><span className="legend-dot stock"></span> Stock</span>
            <span className="legend-item"><span className="legend-dot uncertain"></span> Uncertain</span>
            <span className="legend-item"><span className="legend-dot custom"></span> Custom</span>
          </div>
        </div>
      )}

      {/* Images List */}
      <div className="images-section">
        <h3>Image Analysis ({images.length})</h3>
        <div className="images-list">
          {images.map((image) => (
            <ImageCard key={image.id} image={image} />
          ))}
        </div>
      </div>
    </div>
  );
}

export default Report;
