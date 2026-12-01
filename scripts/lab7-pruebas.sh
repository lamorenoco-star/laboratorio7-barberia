#!/usr/bin/env bash
set -euo pipefail

export APP_ENV=testing APP_DEBUG=false APP_URL=http://localhost
# Esta clave temporal solo se usa para cifrado y sesiones dentro de la suite.
APP_KEY="$(php -r 'echo "base64:", base64_encode(random_bytes(32));')"
export APP_KEY

if [[ -e .env || -L .env || -e .env.testing || -L .env.testing || -e bootstrap/cache/config.php ]]; then
    echo "Ejecuta la suite en la copia del laboratorio sin archivos de entorno ni configuración cacheada." >&2
    exit 2
fi

mkdir -p build/reportes
php vendor/bin/phpunit --log-junit build/reportes/phpunit.xml
