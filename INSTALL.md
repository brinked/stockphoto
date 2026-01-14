# Stock Image Analyzer - Installation Guide

This guide will help you install and deploy the Stock Image Analyzer on your cloud droplet (Ubuntu/Debian).

## Prerequisites

- A cloud server (DigitalOcean droplet, AWS EC2, etc.) with Ubuntu 20.04+ or Debian 11+
- SSH access to your server
- Domain name (optional, but recommended for HTTPS)

## Step 1: Connect to Your Server

```bash
ssh root@your-server-ip
```

## Step 2: Update System Packages

```bash
apt update && apt upgrade -y
```

## Step 3: Install Node.js 20.x

```bash
# Install curl if not present
apt install -y curl

# Add NodeSource repository for Node.js 20.x
curl -fsSL https://deb.nodesource.com/setup_20.x | bash -

# Install Node.js
apt install -y nodejs

# Verify installation
node --version  # Should show v20.x.x
npm --version   # Should show 10.x.x
```

## Step 4: Install Git

```bash
apt install -y git
```

## Step 5: Create Application Directory

```bash
# Create directory for the app
mkdir -p /var/www/stock-image-analyzer
cd /var/www/stock-image-analyzer
```

## Step 6: Upload Your Code

You have several options:

### Option A: Clone from Git (if you push to a repo)
```bash
git clone https://github.com/yourusername/stock-image-analyzer.git .
```

### Option B: Upload via SCP (from your local machine)
```bash
# Run this from your LOCAL machine, not the server
scp -r c:\Users\metro\Desktop\stock-image-analyzer\* root@your-server-ip:/var/www/stock-image-analyzer/
```

### Option C: Upload via SFTP
Use an SFTP client like FileZilla to upload the files.

## Step 7: Install Dependencies

```bash
cd /var/www/stock-image-analyzer

# Install backend dependencies
npm install

# Install frontend dependencies and build
cd client
npm install
npm run build
cd ..
```

## Step 8: Configure Environment Variables

```bash
# Copy the example env file
cp .env.example .env

# Edit the environment file
nano .env
```

Add your API keys:
```
PORT=3001
NODE_ENV=production
ANTHROPIC_API_KEY=sk-ant-your-key-here
OPENAI_API_KEY=sk-your-key-here
```

Save and exit: `Ctrl+X`, then `Y`, then `Enter`

## Step 9: Install PM2 (Process Manager)

PM2 keeps your app running and restarts it if it crashes.

```bash
npm install -g pm2

# Start the application
pm2 start api/server.js --name "stock-image-analyzer"

# Make PM2 start on boot
pm2 startup
pm2 save
```

Useful PM2 commands:
```bash
pm2 status          # Check app status
pm2 logs            # View logs
pm2 restart all     # Restart app
pm2 stop all        # Stop app
```

## Step 10: Install and Configure Nginx (Reverse Proxy)

```bash
apt install -y nginx

# Create Nginx configuration
nano /etc/nginx/sites-available/stock-image-analyzer
```

Add this configuration:
```nginx
server {
    listen 80;
    server_name your-domain.com;  # Or your server IP

    location / {
        proxy_pass http://localhost:3001;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_cache_bypass $http_upgrade;
        proxy_read_timeout 300s;
        proxy_connect_timeout 75s;
    }
}
```

Enable the site:
```bash
ln -s /etc/nginx/sites-available/stock-image-analyzer /etc/nginx/sites-enabled/
rm /etc/nginx/sites-enabled/default  # Remove default site

# Test configuration
nginx -t

# Restart Nginx
systemctl restart nginx
```

## Step 11: Configure Firewall

```bash
ufw allow 22      # SSH
ufw allow 80      # HTTP
ufw allow 443     # HTTPS (for later)
ufw enable
```

## Step 12: (Optional) Setup HTTPS with Let's Encrypt

```bash
apt install -y certbot python3-certbot-nginx

# Get SSL certificate
certbot --nginx -d your-domain.com

# Auto-renewal is set up automatically
```

## Testing Your Installation

1. Visit `http://your-server-ip` or `http://your-domain.com`
2. Enter an article URL and click Analyze
3. Check the results!

## Troubleshooting

### Check if the app is running:
```bash
pm2 status
pm2 logs stock-image-analyzer
```

### Check Nginx logs:
```bash
tail -f /var/log/nginx/error.log
tail -f /var/log/nginx/access.log
```

### Check if ports are listening:
```bash
netstat -tlnp | grep -E '(3001|80)'
```

### Restart everything:
```bash
pm2 restart all
systemctl restart nginx
```

## API Endpoints

Once deployed, your API will be available at:

- `POST /api/analyze` - Analyze an article URL
- `POST /api/analyze-image` - Analyze a single image URL
- `GET /api/providers` - Get available AI providers
- `GET /api/health` - Health check

### Example API Usage:

```bash
curl -X POST http://your-domain.com/api/analyze \
  -H "Content-Type: application/json" \
  -d '{"url": "https://example.com/blog-post", "provider": "claude"}'
```

## Updating the Application

```bash
cd /var/www/stock-image-analyzer

# If using Git:
git pull origin main

# Reinstall dependencies if needed
npm install
cd client && npm install && npm run build && cd ..

# Restart the app
pm2 restart stock-image-analyzer
```
