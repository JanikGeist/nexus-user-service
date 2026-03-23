.PHONY: install start stop test migrate lint

install:
	composer install

start:
	docker compose up -d

stop:
	docker compose down

test:
	php vendor/bin/phpunit

migrate:
	php bin/console doctrine:migrations:migrate --no-interaction

lint:
	php vendor/bin/phpstan analyse src/ || true
