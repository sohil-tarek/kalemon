# Deploying Kalemon to Laravel Cloud

## Cost (checked December 2026)
- **Starter plan:** the first 31 days are free and include $5 of usage credit. After that it costs **$5/month**, and that $5 is also given back as usage credit each month.
- A payment card is required at sign-up.
- Compute and the database **sleep when idle**, so a test API usually stays within the $5 credit.
- Set a **spending limit** in Cloud's billing settings so you can never be charged more than you choose.

## 1. Put the code on GitHub
Run these in `C:\laragon\www\Kalemon`. `.env` and `vendor/` are already in `.gitignore`.

```bash
git init
git add .
git commit -m "Kalemon API"
git branch -M main
git remote add origin https://github.com/<you>/kalemon-api.git
git push -u origin main
```

## 2. Create the app on Laravel Cloud
1. Sign up at https://cloud.laravel.com, choose **Starter**, and connect GitHub.
2. Click **New application**, pick the repo and the `main` branch, and choose region **Frankfurt (eu-central-1)**.
3. On the environment canvas, click **Add database** → **Laravel MySQL**:
   - Use a **Flex** size with scale-to-zero on, and the smallest storage.
   - MySQL matches what we use locally.
   - Cloud sets `DB_*` for you.

## 3. Environment variables
Open the environment's **Settings**, then **Environment variables**, and add:

```ini
APP_NAME=Kalemon
APP_LOCALE=ar
APP_FALLBACK_LOCALE=en
APP_DEBUG=false

# No queue worker on the free setup: send invitation emails during the request.
QUEUE_CONNECTION=sync
CACHE_STORE=database
SESSION_DRIVER=database

# Emails go to the Cloud logs until a real mail service (Resend, Mailgun, …) is added.
MAIL_MAILER=log

# Show Swagger at /docs on the server.
API_DOCS_ENABLED=true

# Your front-end URL (used in invitation and reset links).
FRONTEND_URL=https://your-frontend.example

# The first owner account.
OWNER_NAME=سارة
OWNER_EMAIL=you@yourdomain.com
OWNER_PASSWORD=choose-a-strong-password

# Set true only if you want the prototype demo data online.
SEED_DEMO_DATA=false
```

`APP_KEY` and `APP_URL` are set by Cloud.

## 4. Build and deploy commands
- **Build commands:** keep the defaults (`composer install --no-dev`, `npm ci`, `npm run build`, `php artisan optimize`).
- **Deploy commands:** `php artisan migrate --force`
- **PHP version:** 8.4. 8.3 also works.

Click **Deploy**.

## 5. Seed once
After the first deploy, open the environment's **Commands** tab and run:

```bash
php artisan db:seed --force
```

This creates the countries, the content types and the owner account. It is safe to run again: it never resets the owner's password. If `SEED_DEMO_DATA=true`, it also loads the demo courses, schools and learners. Run the demo data **only once** per database.

## 6. Check
- `https://<your-app>.laravel.cloud/up`: health check.
- `https://<your-app>.laravel.cloud/docs`: Swagger. Log in with `OWNER_EMAIL` / `OWNER_PASSWORD`.

From then on, every `git push` to `main` deploys automatically.

## Later
- **Real emails:** add a mail service and set the `MAIL_*` variables.
- **Background jobs:** add a **Managed queue** (Starter allows 1). It needs `composer require aws/aws-sdk-php`; Cloud then sets `QUEUE_CONNECTION=cloud`.
- **File uploads** (media, Excel import): attach an object-storage bucket and `composer require league/flysystem-aws-s3-v3`. The server's own disk is wiped on every deploy.
