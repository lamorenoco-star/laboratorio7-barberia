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

reportes=build/reportes
mkdir -p "$reportes"
rm -rf -- "$reportes/cobertura"
rm -f -- "$reportes/phpunit.xml" "$reportes/clover.xml"

php -d memory_limit=512M -d xdebug.mode=coverage vendor/bin/phpunit \
    --log-junit "$reportes/phpunit.xml" \
    --coverage-clover "$reportes/clover.xml" \
    --coverage-html "$reportes/cobertura"

php scripts/lab7-cobertura.php "$reportes/clover.xml" 80 "${LAB7_COVERAGE_SCOPE:-reservas}"
