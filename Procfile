release: bash bin/release.sh
web: vendor/bin/heroku-php-apache2 public/
worker: php artisan queue:work --tries=3 --timeout=90 --sleep=3
scheduler: php artisan schedule:work
