# Shortcuts for the Docker setup. See docs/09-contributing-and-ci.md.
DC = docker compose
EXEC = $(DC) exec app

.PHONY: up down build install migrate seed demo test test-mysql shell logs css lint

up:            ## Start app, MariaDB, Mailpit and the Tailwind watcher
	$(DC) up -d
down:          ## Stop everything
	$(DC) down
build:         ## Rebuild images
	$(DC) build
install:       ## Install Composer packages
	$(EXEC) composer install
migrate:       ## Run database migrations
	$(EXEC) php bin/migrate
seed:          ## Seed lookups, permissions and role templates
	$(EXEC) php bin/seed
demo:          ## Seed the fake demo school (local only)
	$(EXEC) php bin/seed --demo
test:          ## Run the tests against MariaDB (uses the derevadesk_test database)
	$(DC) exec -e DB_DATABASE=derevadesk_test app vendor/bin/phpunit
test-mysql:    ## Run the tests against MySQL 8
	$(DC) --profile mysql up -d --wait mysql
	$(DC) exec -e DB_HOST=mysql -e DB_DATABASE=derevadesk_test app vendor/bin/phpunit
shell:         ## Open a shell in the app container
	$(EXEC) bash
logs:          ## Follow container logs
	$(DC) logs -f
css:           ## One-off minified Tailwind build
	$(DC) run --rm tailwind tailwindcss -i resources/css/app.css -o public/assets/app.css --minify
lint:          ## PHP syntax check
	$(EXEC) composer lint
