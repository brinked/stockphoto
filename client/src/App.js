import React, { useState, useEffect } from 'react';
import './App.css';
import UrlInput from './components/UrlInput';
import Report from './components/Report';
import LoadingSpinner from './components/LoadingSpinner';

function App() {
  const [providers, setProviders] = useState([]);
  const [selectedProvider, setSelectedProvider] = useState('claude');
  const [isLoading, setIsLoading] = useState(false);
  const [results, setResults] = useState(null);
  const [error, setError] = useState(null);
  const [progress, setProgress] = useState('');

  // Fetch available providers on mount
  useEffect(() => {
    fetchProviders();
  }, []);

  const fetchProviders = async () => {
    try {
      const response = await fetch('/api/providers');
      const data = await response.json();
      setProviders(data.providers);
      if (data.defaultProvider) {
        setSelectedProvider(data.defaultProvider);
      }
    } catch (err) {
      console.error('Failed to fetch providers:', err);
    }
  };

  const analyzeArticle = async (url) => {
    setIsLoading(true);
    setError(null);
    setResults(null);
    setProgress('Fetching article...');

    try {
      setProgress('Scraping images from article...');

      const response = await fetch('/api/analyze', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({
          url,
          provider: selectedProvider,
          maxImages: 10
        })
      });

      const data = await response.json();

      if (!response.ok) {
        throw new Error(data.error || 'Analysis failed');
      }

      setResults(data);
      setProgress('');

    } catch (err) {
      setError(err.message);
      setProgress('');
    } finally {
      setIsLoading(false);
    }
  };

  const analyzeImage = async (imageUrl) => {
    setIsLoading(true);
    setError(null);
    setResults(null);
    setProgress('Analyzing image...');

    try {
      const response = await fetch('/api/analyze-image', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({
          imageUrl,
          provider: selectedProvider
        })
      });

      const data = await response.json();

      if (!response.ok) {
        throw new Error(data.error || 'Analysis failed');
      }

      // Wrap single image result in article-like structure
      setResults({
        success: true,
        url: imageUrl,
        article: { title: 'Single Image Analysis' },
        provider: selectedProvider,
        images: [{
          id: 'single',
          url: imageUrl,
          filename: data.filename,
          exif: data.exif,
          vision: data.vision,
          scoring: data.scoring
        }],
        stats: {
          totalImages: 1,
          analyzedImages: 1,
          averageStockScore: data.scoring?.finalScore || 0,
          stockCount: data.scoring?.verdict === 'LIKELY_STOCK' ? 1 : 0,
          customCount: data.scoring?.verdict === 'LIKELY_CUSTOM' ? 1 : 0,
          uncertainCount: data.scoring?.verdict === 'UNCERTAIN' ? 1 : 0,
          overallVerdict: data.scoring?.verdict || 'UNKNOWN'
        },
        analyzedAt: data.analyzedAt
      });
      setProgress('');

    } catch (err) {
      setError(err.message);
      setProgress('');
    } finally {
      setIsLoading(false);
    }
  };

  const handleSubmit = (url, isImageUrl) => {
    if (isImageUrl) {
      analyzeImage(url);
    } else {
      analyzeArticle(url);
    }
  };

  const handleReset = () => {
    setResults(null);
    setError(null);
  };

  return (
    <div className="app">
      <header className="header">
        <h1>Stock Image Analyzer</h1>
        <p>Detect stock photos vs custom/original images using AI</p>
      </header>

      <main className="main">
        {!results && (
          <UrlInput
            onSubmit={handleSubmit}
            isLoading={isLoading}
            providers={providers}
            selectedProvider={selectedProvider}
            onProviderChange={setSelectedProvider}
          />
        )}

        {isLoading && (
          <LoadingSpinner message={progress} />
        )}

        {error && (
          <div className="error-container">
            <div className="error-icon">!</div>
            <h3>Analysis Failed</h3>
            <p>{error}</p>
            <button onClick={handleReset} className="btn btn-secondary">
              Try Again
            </button>
          </div>
        )}

        {results && !isLoading && (
          <Report results={results} onReset={handleReset} />
        )}
      </main>

      <footer className="footer">
        <p>Powered by Claude & OpenAI Vision APIs</p>
      </footer>
    </div>
  );
}

export default App;
