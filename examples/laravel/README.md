# Laravel quickstart

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
composer install
composer test
```

The fixture covers the automatic validation of the trait, and explicit response assertions with the `auto_assert` / `auto_validate_request` switches off. Settings live in [`gesso.php`](gesso.php) beside `phpunit.xml.dist` (there is no `config/gesso.php` to publish); its PHPUnit extension prints endpoint coverage.
