# Deployment Guide

This guide covers deploying the Cohort Enrollment Platform to production.

## Prerequisites

- Completed development setup
- Production Laravel backend
- Production Paystack account
- cPanel hosting account
- Domain name (optional but recommended)

## Pre-Deployment Checklist

- [ ] All environment variables configured
- [ ] Database migrations run on production database
- [ ] API endpoints tested and verified
- [ ] Payment integration tested with Paystack test mode
- [ ] Email transport configured in Laravel
- [ ] Admin user created
- [ ] SSL certificate configured
- [ ] Error tracking set up (Sentry, etc.)

## Step 1: Set Up Production Backend

### 1.1 Deploy Laravel Application

1. Deploy the Laravel application in the `backend` directory to your server (e.g., DigitalOcean, AWS).
2. Configure your web server (Nginx, Apache).
3. Set up a production database (MySQL, PostgreSQL).
4. Run the database migrations: `php artisan migrate --seed`.

### 1.2 Configure Backend

1. Set the `APP_URL` in your backend's `.env` file to your production domain.
2. Configure email settings, queue workers, and other production services.

## Step 2: Configure Paystack Production

1. Complete Paystack account verification
2. Get production API keys
3. Configure webhook URL in your Paystack dashboard to point to your Laravel backend's webhook route (e.g., `https://your-api.com/api/paystack/webhook`).
4. Test webhook integration.

## Step 3: Release to cPanel

Production runs on cPanel. cPanel does not pull from GitHub by itself, and no GitHub workflow deploys the application, so merging into `main` does not change the live site. Releases are made by hand.

### 3.1 Build the Frontend

The server does not build the frontend. It serves the build committed in `backend/public/app`. After a frontend change:

1. Set the `VITE_*` values in `backend/.env`. The build reads them from there.
2. Run `npm run build` from the repository root. This replaces the contents of `backend/public/app`.
3. Check the built site, then commit `backend/public/app`.

### 3.2 Update the Server

1. Back up the database.
2. Copy the new code to the server.
3. In `backend`, run `composer install --no-dev --optimize-autoloader`.
4. Run `php artisan migrate --force`.
5. Rebuild the caches: `php artisan config:cache`, `php artisan route:cache` and `php artisan view:cache`.
6. Publish the frontend. The tasks in `.cpanel.yml` copy `backend/public/app` to `/home/skilltec/public_html/app`. They do nothing else.

The repository does not record how the code is copied to the server (step 2). Add it here.

**The release that includes #119 must not skip the route cache.** It renames the method behind `POST /api/webhooks/paystack`. A route cache built before the release still names the old method, so Paystack notifications fail until `php artisan route:cache` has run. Do step 5 straight after copying the code. Then send an unsigned request, which changes nothing:

```bash
curl -i -X POST https://<api-domain>/api/webhooks/paystack
```

`401 Invalid signature` means the new route is in use. A `500` means the old cache is still there.

## Step 4: Configure the Domain

1. Add the domain in cPanel.
2. Point its DNS records to the hosting account.
3. Enable an SSL certificate for it.

## Step 5: Set Up Monitoring

### 5.1 Error Tracking (Sentry)

1. Create Sentry account
2. Install Sentry SDK:
   ```bash
   npm install @sentry/react
   ```
3. Configure in `main.tsx`:
   ```typescript
   import * as Sentry from "@sentry/react"
   
   Sentry.init({
     dsn: "your-sentry-dsn",
     environment: "production",
   })
   ```

### 5.2 Analytics

- Set up Google Analytics or similar
- Configure in `index.html` or via environment variables

### 5.3 Uptime Monitoring

- Use Uptime Robot or similar service
- Monitor your production URL
- Set up alerts for downtime

## Step 6: Post-Deployment Verification

### 6.1 Test Critical Flows

- [ ] User registration
- [ ] Email verification
- [ ] User login
- [ ] API endpoints responding correctly
- [ ] Database connections are stable
- [ ] File uploads (if applicable)
- [ ] Certificate generation

### 6.2 Performance Testing

- [ ] Page load times
- [ ] API response times
- [ ] Image loading
- [ ] Database query performance

### 6.3 Security Verification

- [ ] HTTPS enabled
- [ ] API authentication policies working
- [ ] Environment variables not exposed
- [ ] CORS configured correctly
- [ ] Rate limiting on API

## Step 7: Continuous Integration

The GitHub Actions workflow `ci.yml` runs on pushes and pull requests to `main` and `develop`. It lints, type checks and builds the frontend, and runs the backend style check and tests.

No workflow deploys the application. The frontend build job reads an optional `VITE_API_URL` repository secret.

## Environment-Specific Configuration

### Development

```env
VITE_APP_URL=http://localhost:5173
NODE_ENV=development
```

### Staging

```env
VITE_APP_URL=https://staging.yourdomain.com
NODE_ENV=production
```

### Production

```env
VITE_APP_URL=https://yourdomain.com
NODE_ENV=production
```

## Rollback Procedure

If a release fails, follow [`BACKUP_AND_RECOVERY.md` §6, Application rollback](./BACKUP_AND_RECOVERY.md#6-application-rollback). In short:

1. Copy the last working release (the previous tag) back to the server.
2. Repeat the dependency, cache and frontend steps in [3.2](#32-update-the-server).
3. Migrations are not undone by restoring the code. If a migration has to be reverted, restore the database backup taken before the release ([`BACKUP_AND_RECOVERY.md` §5](./BACKUP_AND_RECOVERY.md#5-restore-procedure)). Data written after the backup will be lost.

## Backup Strategy

### Database and File Backups

Defined in [`BACKUP_AND_RECOVERY.md`](./BACKUP_AND_RECOVERY.md): a daily cron job runs `backend/scripts/backup.sh` (database and uploaded files, verified, 14 daily and 8 weekly copies kept), plus a manual backup before every release and migration (`BACKUP_KIND=manual`). Restores use `backend/scripts/restore.sh` and are checked with `php artisan db:snapshot-compare`.

### Code Backups

- Git repository serves as code backup
- Tag releases: `git tag v1.0.0 && git push --tags`

## Maintenance

### Regular Tasks

- Monitor error logs weekly
- Review performance metrics monthly
- Update dependencies quarterly
- Security audit annually

### Updates

1. Test updates in development
2. Deploy to staging
3. Verify functionality
4. Deploy to production
5. Monitor for issues

## Troubleshooting

### Build Fails

- Check the output of `npm run build`
- Verify all environment variables are set
- Ensure dependencies are compatible

### Runtime Errors

- Check server logs (Nginx, Laravel logs)
- Review Sentry for error reports

### Performance Issues

- Check database query performance
- Optimize images and assets
- Enable caching where appropriate

## Support

For deployment issues:
1. Check the cPanel and Laravel documentation
2. Review server and application logs
3. Check project logs
4. Contact support if needed

