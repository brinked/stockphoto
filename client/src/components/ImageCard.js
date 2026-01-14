import React, { useState } from 'react';
import './ImageCard.css';

function ImageCard({ image }) {
  const [expanded, setExpanded] = useState(false);
  const [imageError, setImageError] = useState(false);

  const scoring = image.scoring || {};
  const vision = image.vision?.analysis || {};
  const exif = image.exif || {};

  const getVerdictClass = (verdict) => {
    switch (verdict) {
      case 'LIKELY_STOCK':
      case 'STOCK':
        return 'verdict-stock';
      case 'LIKELY_CUSTOM':
      case 'CUSTOM':
        return 'verdict-custom';
      default:
        return 'verdict-uncertain';
    }
  };

  const getVerdictLabel = (verdict) => {
    switch (verdict) {
      case 'LIKELY_STOCK':
      case 'STOCK':
        return 'Likely Stock';
      case 'LIKELY_CUSTOM':
      case 'CUSTOM':
        return 'Likely Custom';
      default:
        return 'Uncertain';
    }
  };

  const getScoreColor = (score) => {
    if (score >= 70) return '#ef4444'; // Red for stock
    if (score >= 40) return '#f59e0b'; // Yellow for uncertain
    return '#22c55e'; // Green for custom
  };

  return (
    <div className={`image-card ${expanded ? 'expanded' : ''}`}>
      <div className="image-card-main" onClick={() => setExpanded(!expanded)}>
        <div className="image-preview">
          {!imageError ? (
            <img
              src={image.url}
              alt={image.alt || image.filename}
              onError={() => setImageError(true)}
            />
          ) : (
            <div className="image-placeholder">
              <span>Image unavailable</span>
            </div>
          )}
        </div>

        <div className="image-info">
          <div className="image-header">
            <h4 className="image-filename" title={image.filename}>
              {image.filename?.length > 40
                ? image.filename.substring(0, 40) + '...'
                : image.filename}
            </h4>
            {scoring.verdict && (
              <span className={`verdict-badge ${getVerdictClass(scoring.verdict)}`}>
                {getVerdictLabel(scoring.verdict)}
              </span>
            )}
          </div>

          {image.error ? (
            <p className="image-error">Error: {image.error}</p>
          ) : (
            <>
              <div className="score-bar-container">
                <div className="score-bar">
                  <div
                    className="score-fill"
                    style={{
                      width: `${scoring.finalScore || 0}%`,
                      backgroundColor: getScoreColor(scoring.finalScore || 0)
                    }}
                  />
                </div>
                <span className="score-value" style={{ color: getScoreColor(scoring.finalScore || 0) }}>
                  {scoring.finalScore || 0}%
                </span>
              </div>

              <p className="score-label">Stock Probability</p>

              {scoring.summary && (
                <p className="image-summary">{scoring.summary}</p>
              )}
            </>
          )}

          <button className="expand-btn">
            {expanded ? 'Show Less' : 'Show Details'}
          </button>
        </div>
      </div>

      {expanded && !image.error && (
        <div className="image-details">
          {/* Vision Analysis */}
          {image.vision?.success && (
            <div className="detail-section">
              <h5>AI Visual Analysis</h5>
              <div className="detail-grid">
                {vision.characteristics && (
                  <div className="characteristics">
                    {Object.entries(vision.characteristics).map(([key, value]) => (
                      <span
                        key={key}
                        className={`char-badge ${value ? 'char-true' : 'char-false'}`}
                      >
                        {key.replace(/([A-Z])/g, ' $1').trim()}
                      </span>
                    ))}
                  </div>
                )}

                {vision.stockIndicators?.length > 0 && (
                  <div className="indicators">
                    <strong>Stock Indicators:</strong>
                    <ul>
                      {vision.stockIndicators.map((indicator, i) => (
                        <li key={i}>{indicator}</li>
                      ))}
                    </ul>
                  </div>
                )}

                {vision.authenticityIndicators?.length > 0 && (
                  <div className="indicators">
                    <strong>Authenticity Markers:</strong>
                    <ul>
                      {vision.authenticityIndicators.map((indicator, i) => (
                        <li key={i}>{indicator}</li>
                      ))}
                    </ul>
                  </div>
                )}

                {vision.reasoning && (
                  <div className="reasoning">
                    <strong>Analysis:</strong>
                    <p>{vision.reasoning}</p>
                  </div>
                )}
              </div>

              {image.vision.provider === 'combined' && vision.providerScores && (
                <div className="provider-scores">
                  <span>Claude: {vision.providerScores.claude}%</span>
                  <span>OpenAI: {vision.providerScores.openai}%</span>
                </div>
              )}
            </div>
          )}

          {/* EXIF/Metadata Analysis */}
          <div className="detail-section">
            <h5>Metadata Analysis</h5>
            <div className="exif-data">
              {/* Basic file info */}
              <div className="exif-grid">
                {exif.dimensions && (
                  <div className="exif-item">
                    <span className="exif-label">Dimensions</span>
                    <span className="exif-value">
                      {exif.dimensions.width} x {exif.dimensions.height}
                    </span>
                  </div>
                )}
                {exif.fileType && (
                  <div className="exif-item">
                    <span className="exif-label">Format</span>
                    <span className="exif-value">{exif.fileType}</span>
                  </div>
                )}
                {exif.metadata?.exif?.make && (
                  <div className="exif-item">
                    <span className="exif-label">Camera</span>
                    <span className="exif-value">
                      {exif.metadata.exif.make} {exif.metadata.exif.model}
                    </span>
                  </div>
                )}
                {exif.metadata?.exif?.software && (
                  <div className="exif-item">
                    <span className="exif-label">Software</span>
                    <span className="exif-value">{exif.metadata.exif.software}</span>
                  </div>
                )}
                {exif.metadata?.exif?.copyright && (
                  <div className="exif-item">
                    <span className="exif-label">Copyright</span>
                    <span className="exif-value">{exif.metadata.exif.copyright}</span>
                  </div>
                )}
                {exif.metadata?.exif?.dateTime && (
                  <div className="exif-item">
                    <span className="exif-label">Date Taken</span>
                    <span className="exif-value">
                      {new Date(exif.metadata.exif.dateTime * 1000).toLocaleDateString()}
                    </span>
                  </div>
                )}
              </div>

              {/* Filename analysis note */}
              {exif.filenameAnalysis && (
                <div className="filename-analysis">
                  <strong>Filename Analysis:</strong>
                  <p className="filename-full">{image.filename}</p>
                  {exif.filenameAnalysis.hasStockPattern && (
                    <span className="indicator-badge stock">Stock-like filename pattern</span>
                  )}
                  {exif.filenameAnalysis.hasUuidPattern && (
                    <span className="indicator-badge neutral">UUID/hash in filename</span>
                  )}
                </div>
              )}

              {/* EXIF presence status */}
              <div className="exif-status">
                <span className={`exif-badge ${exif.hasExif ? 'has-exif' : 'no-exif'}`}>
                  {exif.hasExif ? 'EXIF Data Found' : 'No EXIF Data'}
                </span>
                {!exif.hasExif && (
                  <p className="exif-note">
                    No camera metadata found. This could indicate the image was processed,
                    downloaded from a stock site, or had metadata stripped.
                  </p>
                )}
              </div>

              {exif.stockIndicators?.length > 0 && (
                <div className="exif-indicators">
                  <strong>Metadata Stock Indicators:</strong>
                  <ul>
                    {exif.stockIndicators.map((indicator, i) => (
                      <li key={i}>
                        <span className={`confidence-${indicator.confidence}`}>
                          [{indicator.confidence}]
                        </span>
                        {' '}{indicator.reason}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </div>
          </div>

          {/* Score Breakdown */}
          {scoring.breakdown && (
            <div className="detail-section">
              <h5>Score Breakdown</h5>
              <div className="breakdown-grid">
                <div className="breakdown-item">
                  <span className="breakdown-label">EXIF Score</span>
                  <span className="breakdown-value">
                    {scoring.breakdown.exifScore}% (weight: {Math.round(scoring.breakdown.exifWeight * 100)}%)
                  </span>
                </div>
                <div className="breakdown-item">
                  <span className="breakdown-label">Vision Score</span>
                  <span className="breakdown-value">
                    {scoring.breakdown.visionScore}% (weight: {Math.round(scoring.breakdown.visionWeight * 100)}%)
                  </span>
                </div>
                <div className="breakdown-item">
                  <span className="breakdown-label">Confidence</span>
                  <span className="breakdown-value">{scoring.confidence}%</span>
                </div>
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

export default ImageCard;
