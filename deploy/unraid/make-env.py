"""Arma laravel.env para Unraid a partir del .env local, sin mostrar ningún valor.

    python3 deploy/unraid/make-env.py .env <contraseña de la base> salida.env

Copia todo (claves de OpenAI, APP_KEY, Google Play...) y cambia solo lo que depende del servidor.
"""
import sys

source, db_password, target = sys.argv[1], sys.argv[2], sys.argv[3]

overrides = {
    "APP_ENV": "staging",
    "APP_DEBUG": "false",
    "APP_URL": "https://apiophim.arcxvi.stream",
    "DB_CONNECTION": "mysql",
    "DB_HOST": "db",
    "DB_PORT": "3306",
    "DB_DATABASE": "ophim",
    "DB_USERNAME": "ophim",
    "DB_PASSWORD": db_password,
    # Solo le llegan pedidos del túnel y de la red de la casa.
    "TRUSTED_PROXIES": "*",
    "FCM_CREDENTIALS": "/var/www/html/storage/app/firebase.json",
    "LOG_LEVEL": "warning",
}

lines, seen = [], set()
for line in open(source, encoding="utf-8").read().splitlines():
    key = line.split("=", 1)[0].strip() if "=" in line and not line.lstrip().startswith("#") else None
    if key in overrides:
        lines.append(f"{key}={overrides[key]}")
        seen.add(key)
    else:
        lines.append(line)
for key, value in overrides.items():
    if key not in seen:
        lines.append(f"{key}={value}")

with open(target, "w", encoding="utf-8") as out:
    out.write("\n".join(lines) + "\n")
print(f"{target}: {len(lines)} líneas, {len(overrides)} cambiadas para el servidor")
