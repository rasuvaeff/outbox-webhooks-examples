# No PHP on the host needed: everything runs in the composer:2 image, which
# has pdo_sqlite. COMPOSER_HOME is kept between runs so installs reuse the cache.
DOCKER := docker run --rm -u "$$(id -u):$$(id -g)" -e HOME=/tmp \
	-v "$$HOME/.composer-docker":/composer-home -e COMPOSER_HOME=/composer-home \
	-v "$$PWD":/app

EXAMPLES := plain symfony laravel

.PHONY: install demo $(addprefix demo-,$(EXAMPLES)) lint

install:
	@for dir in receiver $(EXAMPLES); do \
		$(DOCKER) -w /app/$$dir composer:2 composer install --no-interaction --no-progress || exit 1; \
	done

demo: $(addprefix demo-,$(EXAMPLES))

$(addprefix demo-,$(EXAMPLES)): demo-%:
	$(DOCKER) -w /app composer:2 php demo.php $*

lint:
	$(DOCKER) -w /app composer:2 sh -c 'find demo.php receiver/public plain/bin plain/src symfony/bin symfony/config symfony/src laravel/app laravel/bootstrap laravel/config laravel/database laravel/artisan -type f \( -name "*.php" -o -name console -o -name artisan \) -exec php -l {} \; | grep -v "^No syntax errors" || true'
