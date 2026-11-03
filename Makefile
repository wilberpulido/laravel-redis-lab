# Shortcuts for the Docker environment (compose.yaml). `make help` lists them.

# Exported so compose.yaml runs the containers as the host user (see `user:` there).
export UID := $(shell id -u)
export GID := $(shell id -g)

EXEC = docker compose exec app

.PHONY: help up down artisan redis-cli test shell

help:
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-10s %s\n", $$1, $$2}'

up: ## Build and start all services in the background
	docker compose up -d --build

down: ## Stop and remove the containers (named volumes survive)
	docker compose down

artisan: ## Run artisan: make artisan c="migrate"
	$(EXEC) php artisan $(c)

redis-cli: ## Open redis-cli inside the redis container
	docker compose exec redis redis-cli

test: ## Run the test suite
	$(EXEC) php artisan test

shell: ## Shell inside the app container
	$(EXEC) bash
