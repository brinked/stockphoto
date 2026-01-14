const OpenAI = require('openai');

/**
 * OpenAI Vision service for analyzing images
 */
class OpenAIVisionAnalyzer {
  constructor() {
    this.client = new OpenAI({
      apiKey: process.env.OPENAI_API_KEY
    });
    this.model = 'gpt-4o';
  }

  /**
   * Analyze an image for stock photo characteristics
   * @param {Buffer} imageBuffer - The image as a buffer
   * @param {string} contentType - The MIME type of the image
   * @param {object} context - Additional context (filename, alt text, etc.)
   */
  async analyzeImage(imageBuffer, contentType, context = {}) {
    try {
      const base64Image = imageBuffer.toString('base64');

      // Determine media type
      const mediaType = this.normalizeMediaType(contentType);
      if (!mediaType) {
        return {
          success: false,
          error: 'Unsupported image format',
          provider: 'openai'
        };
      }

      const prompt = this.buildPrompt(context);
      const dataUrl = `data:${mediaType};base64,${base64Image}`;

      const response = await this.client.chat.completions.create({
        model: this.model,
        max_tokens: 1024,
        messages: [
          {
            role: 'user',
            content: [
              {
                type: 'text',
                text: prompt
              },
              {
                type: 'image_url',
                image_url: {
                  url: dataUrl,
                  detail: 'high'
                }
              }
            ]
          }
        ]
      });

      const analysis = this.parseResponse(response.choices[0].message.content);

      return {
        success: true,
        provider: 'openai',
        model: this.model,
        analysis: analysis,
        rawResponse: response.choices[0].message.content
      };

    } catch (error) {
      return {
        success: false,
        provider: 'openai',
        error: error.message
      };
    }
  }

  /**
   * Build the analysis prompt
   */
  buildPrompt(context) {
    let contextInfo = '';
    if (context.filename) {
      contextInfo += `\nFilename: ${context.filename}`;
    }
    if (context.alt) {
      contextInfo += `\nAlt text: ${context.alt}`;
    }
    if (context.caption) {
      contextInfo += `\nCaption: ${context.caption}`;
    }

    return `Analyze this image to determine if it is likely a STOCK PHOTO or a CUSTOM/ORIGINAL image.

${contextInfo ? 'Context information:' + contextInfo : ''}

Evaluate the following characteristics and provide your analysis:

1. **Composition & Lighting**: Is the lighting professionally staged? Is the composition overly perfect or generic?

2. **Subject Matter**: Does it show common stock photo tropes like:
   - Diverse group of people in office setting
   - Handshakes or business meetings
   - Overly happy/posed people
   - Generic lifestyle scenes
   - Abstract backgrounds or patterns
   - Isolated objects on white/clean backgrounds

3. **Authenticity Markers**: Look for signs of authenticity:
   - Brand-specific elements (logos, unique products)
   - Candid/natural moments
   - Location-specific details
   - Imperfections that suggest real-world capture
   - Unique or unconventional subjects

4. **Production Quality**: Professional stock-level production or more amateur/authentic feel?

5. **Visual Clichés**: Any obvious stock photo clichés present?

Respond in this exact JSON format:
{
  "verdict": "STOCK" or "CUSTOM" or "UNCERTAIN",
  "confidence": 0-100,
  "stockProbability": 0-100,
  "characteristics": {
    "professionalLighting": true/false,
    "genericSubject": true/false,
    "posedOrStaged": true/false,
    "stockClichesPresent": true/false,
    "brandSpecificElements": true/false,
    "authenticMarkers": true/false
  },
  "stockIndicators": ["list of specific stock photo indicators found"],
  "authenticityIndicators": ["list of authenticity markers found"],
  "reasoning": "Brief explanation of your analysis"
}`;
  }

  /**
   * Parse the AI response into structured data
   */
  parseResponse(responseText) {
    try {
      // Try to extract JSON from the response
      const jsonMatch = responseText.match(/\{[\s\S]*\}/);
      if (jsonMatch) {
        return JSON.parse(jsonMatch[0]);
      }
    } catch (e) {
      // If JSON parsing fails, return structured error
    }

    // Fallback: return raw text with default structure
    return {
      verdict: 'UNCERTAIN',
      confidence: 50,
      stockProbability: 50,
      characteristics: {},
      stockIndicators: [],
      authenticityIndicators: [],
      reasoning: responseText,
      parseError: true
    };
  }

  /**
   * Normalize content type to valid media type
   */
  normalizeMediaType(contentType) {
    if (!contentType) return 'image/jpeg';

    const type = contentType.toLowerCase().split(';')[0].trim();

    const supportedTypes = {
      'image/jpeg': 'image/jpeg',
      'image/jpg': 'image/jpeg',
      'image/png': 'image/png',
      'image/gif': 'image/gif',
      'image/webp': 'image/webp'
    };

    return supportedTypes[type] || null;
  }
}

module.exports = { OpenAIVisionAnalyzer };
