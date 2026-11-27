# Backend de la app móvil en Unraid

`https://apiophim.arcxvi.stream`: el mismo backend que corre en la Mac, en contenedores aparte de la demo web
(todo se llama `ophim-*`, red `ophim`, datos en `/mnt/user/appdata/ophim`).

Cloudflare: el túnel que ya corre en Unraid (`Unraid-Cloudflared-Tunnel`, configurado desde el panel de
Zero Trust) tiene el hostname público `apiophim.arcxvi.stream` → `http://10.10.20.20:8095`.

| Contenedor | Qué hace |
|---|---|
| `ophim-app` | Apache + PHP 8.3; al arrancar corre las migraciones. Puerto 8095 del servidor |
| `ophim-worker` | La cola (`queue:work`): notificaciones push |
| `ophim-scheduler` | Tareas programadas (`schedule:work`): ANMAT, vencimientos, eventos |
| `ophim-db` | MySQL 8.0, datos en `./mysql` |

En el servidor, `/mnt/user/appdata/ophim/`:

- `.env`: `DB_PASSWORD` y `DB_ROOT_PASSWORD` (variables de `docker-compose.yml`).
- `laravel.env`: la config de Laravel, armada con `make-env.py` desde el `.env` de la Mac.
- `storage/`: lo de `storage/app` (incluye `firebase.json` para las push) y los logs.

## Actualizar

Desde la Mac, en la raíz del repo:

```bash
UNRAID=root@10.10.20.20 deploy/unraid/deploy.sh
```

Sube el código, reconstruye la imagen y reinicia los contenedores; las migraciones corren solas.

## Ver qué pasa

```bash
ssh -i ~/.ssh/ophi_unraid root@10.10.20.20 "cd /mnt/user/appdata/ophim && docker compose ps && docker compose logs --tail 50 app worker"
```
