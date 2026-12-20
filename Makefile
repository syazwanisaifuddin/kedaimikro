.PHONY: install dev stop test test-php test-node e2e screenshots up down

install:            ## Install PHP and Node dependencies
	cd services/product-service && composer install
	cd services/order-service && composer install
	cd services/notification-service && npm ci

dev:                ## Run everything locally without Docker
	scripts/dev.sh --fresh

stop:               ## Stop the local processes
	scripts/stop.sh

test: test-php test-node   ## Unit + HTTP tests for every service

test-php:
	cd services/product-service && vendor/bin/phpunit
	cd services/order-service && vendor/bin/phpunit

test-node:
	cd services/api-gateway && npm test
	cd services/notification-service && npm test
	cd tools/dev-broker && npm test

e2e:                ## Boot the system and run the end-to-end scenarios
	node tests/e2e/e2e.mjs

screenshots:        ## Regenerate docs/screenshots (needs Playwright)
	node scripts/screenshots.mjs

up:                 ## Full stack with RabbitMQ + PostgreSQL
	docker compose up --build

down:
	docker compose down -v
