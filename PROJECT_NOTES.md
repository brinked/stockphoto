# Stock Image Analyzer - Project Notes

## What This Project Does
Analyzes article/blog images to determine if they are **stock photos** or **custom/original** images using:
1. **AI Vision Analysis** (Claude or OpenAI GPT-4V) - visually inspects images for stock photo characteristics
2. **EXIF/Metadata Analysis** - checks copyright fields, filenames, camera info for stock agency signatures

## Tech Stack
- **Backend**: Node.js + Express
- **Frontend**: React
- **AI APIs**: Claude Vision (Anthropic) and/or OpenAI GPT-4V

## Project Status: COMPLETE (Not Yet Deployed)

### What's Done:
- [x] Backend API server (Express)
- [x] Article scraper (extracts images from URLs)
- [x] EXIF/metadata analyzer
- [x] Claude Vision integration
- [x] OpenAI Vision integration
- [x] Scoring engine (combines signals)
- [x] API routes (`/api/analyze`, `/api/analyze-image`, `/api/providers`)
- [x] React frontend (URL input, loading, results report)
- [x] Installation documentation

### What's Left To Do:
- [ ] Deploy to cloud droplet (see INSTALL.md)
- [ ] Add your API keys to `.env` file
- [ ] Test with real articles

## File Structure
```
stock-image-analyzer/
├── api/
│   ├── server.js              # Express server entry point
│   ├── routes/analyze.js      # API endpoints
│   └── services/
│       ├── scraper.js         # HTML parsing, image extraction
│       ├── exifAnalyzer.js    # EXIF/metadata analysis
│       ├── claudeVision.js    # Claude API integration
│       ├── openaiVision.js    # OpenAI API integration
│       └── scorer.js          # Scoring engine
├── client/                    # React frontend
│   ├── src/
│   │   ├── App.js            # Main app component
│   │   └── components/       # UI components
│   └── package.json
├── package.json               # Backend dependencies
├── .env.example              # Environment template
├── INSTALL.md                # Deployment instructions
└── PROJECT_NOTES.md          # This file
```

## To Continue Development

### On your home computer:
1. Copy this folder to your home computer
2. Open folder in VS Code
3. Open Claude Code extension
4. Say: "I'm continuing work on the stock image analyzer. Check PROJECT_NOTES.md for context."

### To run locally for testing:
```bash
# Terminal 1 - Backend
npm install
cp .env.example .env
# Edit .env and add your API keys
npm start

# Terminal 2 - Frontend
cd client
npm install
npm start
```

### To deploy to cloud:
See INSTALL.md for full instructions.

## API Keys Needed
- **Anthropic**: https://console.anthropic.com/ (for Claude Vision)
- **OpenAI**: https://platform.openai.com/api-keys (for GPT-4V)

You need at least one of these configured in `.env`
