# Deploy Kalemon for free: Render + Aiven

Hosting is free with no card: **Render** runs the API, **Aiven** hosts the PostgreSQL database.
After 15 minutes with no traffic the API sleeps, and the first request after that takes about 1 minute.

## 1. Database (Aiven)
1. Sign up at https://aiven.io. No card is needed.
2. **Create service → PostgreSQL → Free plan**. Pick a region close to Frankfurt.
3. When it's running, copy the **Service URI** from the overview page. It looks like
   `postgres://avnadmin:XXXX@pg-xxx.aivencloud.com:12345/defaultdb?sslmode=require`.

## 2. App key
On your computer, in the project folder, run:
```bash
php artisan key:generate --show
```
Copy the output (`base64:...`).

## 3. Push the code
```bash
git add .
git commit -m "Render deploy"
git push
```

## 4. API (Render)
1. Sign up at https://render.com with GitHub. No card is needed.
2. **New → Blueprint →** pick the `kalemon` repo. Render reads `render.yaml`.
3. Fill in the 4 values it asks for:
   - `APP_KEY`: the `base64:...` from step 2
   - `DB_URL`: the Aiven Service URI from step 1
   - `OWNER_EMAIL` / `OWNER_PASSWORD`: your admin login
4. Click **Apply**. The first build takes about 5–10 minutes.

## 5. Use it
- `https://kalemon-api.onrender.com/`: API info
- `https://kalemon-api.onrender.com/docs`: Swagger (log in with OWNER_EMAIL / OWNER_PASSWORD)
- Base URL for frontends and apps: `https://kalemon-api.onrender.com/api/v1`

Every `git push` redeploys. Migrations and seeding run on every start and are safe to repeat.

## Settings you may change later (Render → Environment)
- `SEED_DEMO_DATA`: `true` loads the demo courses, schools and learners (only once). Set it to `false` for a clean database.
- `CORS_ALLOWED_ORIGINS`: `*` lets any frontend call the API. Set it to your frontend URL(s), comma-separated, to restrict access.
- `MAIL_MAILER`: emails only go to the logs for now. Add a mail service (Resend, Mailgun…) to send them for real.

## Uploaded files (media)
Render's free disk is **wiped on every deploy and restart**, so files uploaded through `/platform/media`
disappear there. That's fine for testing. For real use, point `MEDIA_DISK` at S3-compatible storage
(for example Cloudflare R2 or Backblaze B2):
1. Run `composer require league/flysystem-aws-s3-v3` locally, then commit and push.
2. In Render → Environment set `MEDIA_DISK=s3` and the `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`,
   `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT` and `AWS_URL` values from your storage provider.
