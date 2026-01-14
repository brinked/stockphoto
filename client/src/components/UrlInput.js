import React, { useState } from 'react';
import './UrlInput.css';

function UrlInput({ onSubmit, isLoading, providers, selectedProvider, onProviderChange }) {
  const [url, setUrl] = useState('');
  const [inputType, setInputType] = useState('article'); // 'article' or 'image'

  const handleSubmit = (e) => {
    e.preventDefault();
    if (!url.trim()) return;
    onSubmit(url.trim(), inputType === 'image');
  };

  const isValidUrl = (string) => {
    try {
      new URL(string);
      return true;
    } catch (_) {
      return false;
    }
  };

  return (
    <div className="url-input-container">
      <div className="input-card">
        <div className="input-type-toggle">
          <button
            type="button"
            className={`toggle-btn ${inputType === 'article' ? 'active' : ''}`}
            onClick={() => setInputType('article')}
          >
            Analyze Article
          </button>
          <button
            type="button"
            className={`toggle-btn ${inputType === 'image' ? 'active' : ''}`}
            onClick={() => setInputType('image')}
          >
            Analyze Single Image
          </button>
        </div>

        <form onSubmit={handleSubmit}>
          <div className="input-group">
            <input
              type="url"
              value={url}
              onChange={(e) => setUrl(e.target.value)}
              placeholder={inputType === 'article'
                ? 'Enter article URL (e.g., https://example.com/blog/post)'
                : 'Enter image URL (e.g., https://example.com/image.jpg)'}
              className="url-input"
              disabled={isLoading}
            />
          </div>

          <div className="options-row">
            <div className="provider-select">
              <label htmlFor="provider">AI Provider:</label>
              <select
                id="provider"
                value={selectedProvider}
                onChange={(e) => onProviderChange(e.target.value)}
                disabled={isLoading || providers.length === 0}
              >
                {providers.map(p => (
                  <option key={p.id} value={p.id}>{p.name}</option>
                ))}
                {providers.length === 0 && (
                  <option value="">No providers configured</option>
                )}
              </select>
            </div>

            <button
              type="submit"
              className="btn btn-primary submit-btn"
              disabled={isLoading || !isValidUrl(url)}
            >
              {isLoading ? 'Analyzing...' : 'Analyze'}
            </button>
          </div>
        </form>

        <div className="input-help">
          <p>
            {inputType === 'article'
              ? 'Enter a blog post or article URL. We\'ll extract all images and analyze each one.'
              : 'Enter a direct image URL to analyze a single image.'}
          </p>
        </div>
      </div>

      <div className="features-grid">
        <div className="feature-card">
          <div className="feature-icon">AI</div>
          <h3>AI Visual Analysis</h3>
          <p>Uses Claude or GPT-4 Vision to detect stock photo characteristics like generic subjects, staged poses, and visual cliches.</p>
        </div>
        <div className="feature-card">
          <div className="feature-icon">EXIF</div>
          <h3>Metadata Inspection</h3>
          <p>Analyzes EXIF data, copyright fields, and filename patterns for stock agency signatures.</p>
        </div>
        <div className="feature-card">
          <div className="feature-icon">%</div>
          <h3>Confidence Scoring</h3>
          <p>Combines multiple signals to produce a stock probability score with detailed breakdown.</p>
        </div>
      </div>
    </div>
  );
}

export default UrlInput;
