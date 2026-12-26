# Deploy en Producción (Ubuntu + GitHub Deploy Keys)

## 1. Requisitos previos
- PHP 8.2+ con `bcmath curl dom gd intl libxml mbstring openssl pdo_mysql redis SimpleXML xml xmlreader xmlwriter zip`.
- Composer 2, MySQL 8, Redis, Supervisor, Nginx y Node 20 LTS + `pnpm@9` (solo para build frontend).
- Permisos: `sudo chown -R www-data:www-data /var/www/api_pos_le/storage /var/www/api_pos_le/bootstrap/cache`.

## 2. Deploy Keys (solo lectura, una por repo)
```bash
ssh-keygen -t ed25519 -C "prod-api" -f ~/.ssh/github_api -N ""
ssh-keygen -t ed25519 -C "prod-web" -f ~/.ssh/github_web -N ""
```
Agregar cada `.pub` en GitHub → Repo → **Settings → Deploy keys** (sin permisos de escritura) y configurar `~/.ssh/config` con alias para `api_pos_le` y `admin_pos_ot`.

## 3. Secrets fuera de Git
- Copiar `.env.production.example` a `/var/www/api_pos_le/.env`, completar claves y generar `APP_KEY` / `JWT_SECRET`.
- Ubicar la firma electrónica `.p12` fuera del repo (ej. `/var/www/secrets/firma.p12`, `chmod 600`, dueño `www-data`).

## 4. Flujo de actualización (Backend: `api_pos_le`)
```bash
cd /var/www/api_pos_le
# Backup BD antes de migrar
mysqldump -u pos_user -p pos_prod | gzip > /var/backups/pos_$(date +%F_%H%M).sql.gz

git fetch origin --tags
git pull --ff-only origin main
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
```

## 5. Colas y Scheduler
- Copiar `deploy/supervisor-worker.conf.example` a `/etc/supervisor/conf.d/api-pos-worker.conf`, luego `sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl start api-pos-worker:*`.
- Crontab de `www-data`:
  ```cron
  * * * * * cd /var/www/api_pos_le && php artisan schedule:run >> /dev/null 2>&1
  ```

## 6. Flujo de actualización (Frontend: `admin_pos_ot`)
```bash
cd /var/www/admin_pos_ot
git pull --ff-only origin main
pnpm install --frozen-lockfile
pnpm build
# Servir dist/ con Nginx
```

## 7. Rollback rápido
```bash
cd /var/www/api_pos_le
git checkout <tag-o-commit-anterior>
composer install --no-dev --optimize-autoloader --no-interaction
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
# Si la migración fue destructiva, restaurar backup:
# gunzip < /var/backups/pos_YYYY-MM-DD_HHMM.sql.gz | mysql -u pos_user -p pos_prod
```
