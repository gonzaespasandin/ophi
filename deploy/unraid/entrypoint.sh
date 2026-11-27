#!/bin/sh
# Un mismo contenedor, tres papeles: app (Apache), worker (cola) y scheduler (tareas programadas).
set -e
cd /var/www/html

as_www() { runuser -u www-data -- "$@"; }

# storage/ es un volumen: la primera vez viene vacío.
mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions \
    storage/framework/views storage/framework/testing storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# MySQL puede tardar en aceptar conexiones aunque el contenedor ya esté arriba.
wait_for_db() {
    tries=0
    until as_www php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        try { Illuminate\Support\Facades\DB::connection()->getPdo(); exit(0); } catch (Throwable $e) { exit(1); }' >/dev/null 2>&1; do
        tries=$((tries + 1))
        if [ "$tries" -ge 60 ]; then
            echo "La base no responde después de 2 minutos" >&2
            exit 1
        fi
        sleep 2
    done
}

case "${1:-app}" in
    app)
        wait_for_db
        as_www php artisan migrate --force
        # Sin config:cache: con la config en caché, env('TRUSTED_PROXIES') de bootstrap/app.php da null
        # y los links salen con http aunque entren por https desde Cloudflare.
        as_www php artisan view:cache
        exec apache2-foreground
        ;;
    worker)
        wait_for_db
        exec runuser -u www-data -- php artisan queue:work --sleep=3 --tries=3 --max-time=3600
        ;;
    scheduler)
        wait_for_db
        exec runuser -u www-data -- php artisan schedule:work
        ;;
    *)
        exec "$@"
        ;;
esac
