import React from 'react';
import './LoadingSpinner.css';

function LoadingSpinner({ message }) {
  return (
    <div className="loading-container">
      <div className="spinner">
        <div className="spinner-ring"></div>
        <div className="spinner-ring"></div>
        <div className="spinner-ring"></div>
      </div>
      <p className="loading-message">{message || 'Analyzing...'}</p>
      <p className="loading-note">This may take a minute depending on the number of images</p>
    </div>
  );
}

export default LoadingSpinner;
