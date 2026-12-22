# Pruebas automáticas

Se ejecutan sobre un WordPress real con una base de datos desechable.

```bash
composer install
git clone --depth 1 https://github.com/WordPress/WordPress /tmp/wordpress
mysql -e "CREATE DATABASE fasterfy_tests"
vendor/bin/phpunit
```

Variables opcionales: `WP_CORE_DIR`, `WP_TESTS_DB_NAME`, `WP_TESTS_DB_USER`,
`WP_TESTS_DB_PASSWORD`, `WP_TESTS_DB_HOST`.

**La base de datos indicada se borra en cada ejecución**: no uses la de un sitio.
GitHub Actions las ejecuta en cada propuesta de cambios.
