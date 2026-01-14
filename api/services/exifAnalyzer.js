const exifParser = require('exif-parser');
const sizeOf = require('image-size');
const sharp = require('sharp');

/**
 * Known stock photo agency signatures and patterns
 */
const STOCK_INDICATORS = {
  // Copyright field patterns
  copyrightPatterns: [
    /shutterstock/i,
    /istock/i,
    /istockphoto/i,
    /getty/i,
    /adobe\s*stock/i,
    /fotolia/i,
    /dreamstime/i,
    /123rf/i,
    /depositphotos/i,
    /bigstock/i,
    /alamy/i,
    /stocksy/i,
    /unsplash/i,
    /pexels/i,
    /pixabay/i,
    /freepik/i,
    /envato/i,
    /canva/i,
    /stock\s*photo/i,
    /royalty[\s-]*free/i,
    /licensed/i,
    /©.*stock/i
  ],

  // Software patterns that indicate professional/stock editing
  softwarePatterns: [
    /adobe\s*photoshop/i,
    /adobe\s*lightroom/i,
    /capture\s*one/i,
    /phase\s*one/i
  ],

  // Filename patterns suggesting stock origin
  filenamePatterns: [
    /^shutterstock[_-]/i,
    /^istock[_-]/i,
    /^stock[_-]/i,
    /^AdobeStock[_-]/i,
    /^depositphotos[_-]/i,
    /^dreamstime[_-]/i,
    /^123rf[_-]/i,
    /^bigstock[_-]/i,
    /^fotolia[_-]/i,
    /^getty[_-]/i,
    /^pexels[_-]/i,
    /^unsplash[_-]/i,
    /^pixabay[_-]/i,
    /[_-]stock[_-]/i,
    /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/i, // UUID pattern
    /^\d{6,}_/  // Numeric ID prefix (common in stock)
  ],

  // Professional camera models (common in stock photography)
  professionalCameras: [
    /canon\s*eos\s*(5d|6d|1d|r5|r6|r3)/i,
    /nikon\s*(d8|d7|d6|d5|z\s*[6-9])/i,
    /sony\s*(a7|a9|a1)/i,
    /hasselblad/i,
    /phase\s*one/i,
    /leica/i,
    /fujifilm\s*(gfx|x-t[3-5]|x-pro)/i,
    /panasonic\s*(s1|s5|gh[5-6])/i
  ]
};

/**
 * Analyze image EXIF data and metadata for stock photo indicators
 */
class ExifAnalyzer {
  constructor(imageBuffer, filename = '') {
    this.buffer = imageBuffer;
    this.filename = filename;
    this.indicators = [];
    this.metadata = {};
  }

  /**
   * Main analysis method
   */
  async analyze() {
    const results = {
      hasExif: false,
      metadata: {},
      stockIndicators: [],
      stockScore: 0,
      analysis: {},
      dimensions: null,
      fileType: null,
      filenameAnalysis: null
    };

    try {
      // Get image dimensions
      const dimensions = this.getImageDimensions();
      results.dimensions = dimensions;
      results.metadata.dimensions = dimensions;
      results.analysis.dimensions = this.analyzeDimensions(dimensions);

      // Detect file type
      if (dimensions?.type) {
        results.fileType = dimensions.type.toUpperCase();
      }

      // Try sharp metadata first (works with WEBP, PNG, etc.)
      let exifData = await this.parseSharpMetadata();

      // Fall back to exif-parser for JPEG
      if (!exifData) {
        exifData = this.parseExif();
      }

      if (exifData && Object.keys(exifData).length > 0) {
        results.hasExif = true;
        results.metadata.exif = exifData;
        results.analysis.exif = this.analyzeExifData(exifData);
      }

      // Analyze filename
      results.analysis.filename = this.analyzeFilename();
      results.filenameAnalysis = {
        hasStockPattern: results.analysis.filename?.indicators?.some(i => i.type === 'filename'),
        hasUuidPattern: /[a-f0-9]{8}-[a-f0-9]{4}|[a-f0-9]{32}/i.test(this.filename)
      };

      // Compile all stock indicators
      results.stockIndicators = this.compileIndicators(results.analysis);

      // Calculate overall stock probability score from EXIF/metadata
      results.stockScore = this.calculateScore(results);

    } catch (error) {
      results.error = error.message;
    }

    return results;
  }

  /**
   * Parse metadata using sharp (supports WEBP, PNG, AVIF, etc.)
   */
  async parseSharpMetadata() {
    try {
      const metadata = await sharp(this.buffer).metadata();

      const exifData = {};

      // Basic metadata
      if (metadata.width) exifData.width = metadata.width;
      if (metadata.height) exifData.height = metadata.height;
      if (metadata.format) exifData.format = metadata.format;
      if (metadata.space) exifData.colorSpace = metadata.space;
      if (metadata.density) exifData.density = metadata.density;

      // EXIF data (if present)
      if (metadata.exif) {
        try {
          // Parse EXIF buffer using exif-parser
          const parser = exifParser.create(metadata.exif);
          const exifResult = parser.parse();

          if (exifResult.tags) {
            if (exifResult.tags.Make) exifData.make = exifResult.tags.Make;
            if (exifResult.tags.Model) exifData.model = exifResult.tags.Model;
            if (exifResult.tags.Software) exifData.software = exifResult.tags.Software;
            if (exifResult.tags.DateTimeOriginal) exifData.dateTime = exifResult.tags.DateTimeOriginal;
            if (exifResult.tags.Copyright) exifData.copyright = exifResult.tags.Copyright;
            if (exifResult.tags.Artist) exifData.artist = exifResult.tags.Artist;
            if (exifResult.tags.ImageDescription) exifData.imageDescription = exifResult.tags.ImageDescription;
            if (exifResult.tags.ISO) exifData.iso = exifResult.tags.ISO;
            if (exifResult.tags.FNumber) exifData.fNumber = exifResult.tags.FNumber;
            if (exifResult.tags.ExposureTime) exifData.exposureTime = exifResult.tags.ExposureTime;
            if (exifResult.tags.FocalLength) exifData.focalLength = exifResult.tags.FocalLength;
          }
        } catch (e) {
          // EXIF buffer parsing failed, continue with basic metadata
        }
      }

      // ICC profile info
      if (metadata.icc) {
        exifData.hasIccProfile = true;
      }

      return Object.keys(exifData).length > 0 ? exifData : null;

    } catch (e) {
      console.log(`Sharp metadata parsing failed: ${e.message}`);
      return null;
    }
  }

  /**
   * Get image dimensions
   */
  getImageDimensions() {
    try {
      const dimensions = sizeOf(this.buffer);
      return {
        width: dimensions.width,
        height: dimensions.height,
        type: dimensions.type,
        aspectRatio: (dimensions.width / dimensions.height).toFixed(2)
      };
    } catch (e) {
      return null;
    }
  }

  /**
   * Parse EXIF data from buffer
   */
  parseExif() {
    try {
      const parser = exifParser.create(this.buffer);
      const result = parser.parse();

      const exifData = {
        make: result.tags.Make || null,
        model: result.tags.Model || null,
        software: result.tags.Software || null,
        dateTime: result.tags.DateTimeOriginal || result.tags.CreateDate || null,
        copyright: result.tags.Copyright || null,
        artist: result.tags.Artist || null,
        xResolution: result.tags.XResolution || null,
        yResolution: result.tags.YResolution || null,
        resolutionUnit: result.tags.ResolutionUnit || null,
        colorSpace: result.tags.ColorSpace || null,
        exposureTime: result.tags.ExposureTime || null,
        fNumber: result.tags.FNumber || null,
        iso: result.tags.ISO || null,
        focalLength: result.tags.FocalLength || null,
        lens: result.tags.LensModel || result.tags.Lens || null,
        gps: result.tags.GPSLatitude ? {
          latitude: result.tags.GPSLatitude,
          longitude: result.tags.GPSLongitude
        } : null,
        imageDescription: result.tags.ImageDescription || null
      };

      // Clean up null values
      Object.keys(exifData).forEach(key => {
        if (exifData[key] === null) delete exifData[key];
      });

      return Object.keys(exifData).length > 0 ? exifData : null;

    } catch (e) {
      // EXIF parsing failed - not all images have EXIF
      return null;
    }
  }

  /**
   * Analyze EXIF data for stock indicators
   */
  analyzeExifData(exif) {
    const analysis = {
      indicators: [],
      details: {}
    };

    if (!exif) return analysis;

    // Check copyright field
    if (exif.copyright) {
      analysis.details.copyright = exif.copyright;
      for (const pattern of STOCK_INDICATORS.copyrightPatterns) {
        if (pattern.test(exif.copyright)) {
          analysis.indicators.push({
            type: 'copyright',
            value: exif.copyright,
            confidence: 'high',
            reason: 'Copyright field contains stock agency reference'
          });
          break;
        }
      }
    }

    // Check artist field
    if (exif.artist) {
      analysis.details.artist = exif.artist;
      for (const pattern of STOCK_INDICATORS.copyrightPatterns) {
        if (pattern.test(exif.artist)) {
          analysis.indicators.push({
            type: 'artist',
            value: exif.artist,
            confidence: 'high',
            reason: 'Artist field contains stock agency reference'
          });
          break;
        }
      }
    }

    // Check software
    if (exif.software) {
      analysis.details.software = exif.software;
      for (const pattern of STOCK_INDICATORS.softwarePatterns) {
        if (pattern.test(exif.software)) {
          analysis.indicators.push({
            type: 'software',
            value: exif.software,
            confidence: 'low',
            reason: 'Professional editing software detected (common but not conclusive)'
          });
          break;
        }
      }
    }

    // Check camera model
    if (exif.make || exif.model) {
      const camera = `${exif.make || ''} ${exif.model || ''}`.trim();
      analysis.details.camera = camera;
      for (const pattern of STOCK_INDICATORS.professionalCameras) {
        if (pattern.test(camera)) {
          analysis.indicators.push({
            type: 'camera',
            value: camera,
            confidence: 'low',
            reason: 'Professional camera model (common in stock photography)'
          });
          break;
        }
      }
    }

    // Check for stripped EXIF (suspicious for stock)
    const hasMinimalExif = Object.keys(exif).length <= 2;
    if (hasMinimalExif) {
      analysis.indicators.push({
        type: 'stripped_exif',
        value: 'minimal metadata',
        confidence: 'low',
        reason: 'Very limited EXIF data - may have been stripped (common for stock)'
      });
    }

    // Check image description
    if (exif.imageDescription) {
      analysis.details.description = exif.imageDescription;
      if (/stock|licensed|royalty/i.test(exif.imageDescription)) {
        analysis.indicators.push({
          type: 'description',
          value: exif.imageDescription,
          confidence: 'high',
          reason: 'Image description contains stock-related terms'
        });
      }
    }

    return analysis;
  }

  /**
   * Analyze image dimensions for stock patterns
   */
  analyzeDimensions(dimensions) {
    const analysis = {
      indicators: [],
      details: {}
    };

    if (!dimensions) return analysis;

    analysis.details = dimensions;

    // Common stock photo aspect ratios
    const stockAspectRatios = ['1.50', '1.33', '1.78', '1.00', '0.67', '0.75'];
    if (stockAspectRatios.includes(dimensions.aspectRatio)) {
      analysis.indicators.push({
        type: 'aspect_ratio',
        value: dimensions.aspectRatio,
        confidence: 'low',
        reason: 'Common stock photo aspect ratio'
      });
    }

    // Check for standard stock sizes
    const standardSizes = [
      { w: 1920, h: 1080 }, { w: 1920, h: 1280 },
      { w: 3000, h: 2000 }, { w: 4000, h: 2667 },
      { w: 5000, h: 3333 }, { w: 6000, h: 4000 },
      { w: 1200, h: 800 }, { w: 2400, h: 1600 }
    ];

    for (const size of standardSizes) {
      if (dimensions.width === size.w && dimensions.height === size.h) {
        analysis.indicators.push({
          type: 'standard_size',
          value: `${dimensions.width}x${dimensions.height}`,
          confidence: 'low',
          reason: 'Standard stock photo dimensions'
        });
        break;
      }
    }

    return analysis;
  }

  /**
   * Analyze filename for stock patterns
   */
  analyzeFilename() {
    const analysis = {
      indicators: [],
      details: { filename: this.filename }
    };

    if (!this.filename) return analysis;

    // Check filename patterns
    for (const pattern of STOCK_INDICATORS.filenamePatterns) {
      if (pattern.test(this.filename)) {
        analysis.indicators.push({
          type: 'filename',
          value: this.filename,
          confidence: 'high',
          reason: 'Filename matches stock photo naming convention'
        });
        break;
      }
    }

    // Check for generic stock-like names
    const genericPatterns = [
      /business[\s_-]*(people|team|meeting|woman|man)/i,
      /happy[\s_-]*(family|couple|people)/i,
      /abstract[\s_-]*(background|pattern)/i,
      /office[\s_-]*(worker|meeting|space)/i,
      /professional[\s_-]/i,
      /corporate[\s_-]/i
    ];

    for (const pattern of genericPatterns) {
      if (pattern.test(this.filename)) {
        analysis.indicators.push({
          type: 'generic_name',
          value: this.filename,
          confidence: 'medium',
          reason: 'Filename uses generic stock photo terminology'
        });
        break;
      }
    }

    return analysis;
  }

  /**
   * Compile all indicators from analysis
   */
  compileIndicators(analysis) {
    const indicators = [];

    if (analysis.exif?.indicators) {
      indicators.push(...analysis.exif.indicators);
    }
    if (analysis.dimensions?.indicators) {
      indicators.push(...analysis.dimensions.indicators);
    }
    if (analysis.filename?.indicators) {
      indicators.push(...analysis.filename.indicators);
    }

    return indicators;
  }

  /**
   * Calculate stock probability score (0-100) based on metadata
   */
  calculateScore(results) {
    let score = 0;
    const indicators = results.stockIndicators;

    for (const indicator of indicators) {
      switch (indicator.confidence) {
        case 'high':
          score += 30;
          break;
        case 'medium':
          score += 15;
          break;
        case 'low':
          score += 5;
          break;
      }
    }

    // Cap at 100
    return Math.min(score, 100);
  }
}

module.exports = { ExifAnalyzer };
