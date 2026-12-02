.PHONY: up down test analyse check logs shell fresh concurrency

up:            ## Postaví a spustí aplikáciu (migrácie + seed prebehnú automaticky)
	docker compose up -d --build
	@echo "Čakám na aplikáciu..."; until curl -sf http://localhost:8000/up >/dev/null; do sleep 1; done
	@echo "Beží na http://localhost:8000/obchod-a/poukazka"

down:
	docker compose down

test:          ## Spustí testy proti PostgreSQL (databáza vouchers_test)
	docker compose exec app php artisan test

analyse:       ## Statická analýza (Larastan / PHPStan, level max)
	docker compose exec app vendor/bin/phpstan analyse --memory-limit=1G

check: analyse test  ## Pint + Larastan + testy (to isté, čo by bežalo v CI)
	docker compose exec app vendor/bin/pint --test

logs:
	docker compose logs -f app

shell:
	docker compose exec app sh

fresh:         ## Zmaže dáta a znovu nasaduje demo obchody
	docker compose exec app php artisan migrate:fresh --seed --force

concurrency:   ## Paralelne uplatní jednu poukážku 20x a overí, že sa neprečerpala
	./scripts/concurrency-check.sh
