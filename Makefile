.PHONY: deps-stable deps-low cs phpstan tests deptrac generate check-generated fetch-schema fetch-wire-fixtures ci ci-stable ci-lowest

deps-stable:
	composer update --prefer-stable

deps-low:
	composer update --prefer-lowest

cs:
	vendor/bin/php-cs-fixer fix --diff --verbose

phpstan:
	vendor/bin/phpstan --memory-limit=-1

tests:
	vendor/bin/phpunit

deptrac:
	vendor/bin/deptrac analyse

generate:
	php tools/generate-schema.php

check-generated:
	php tools/generate-schema.php --check

fetch-schema:
	php tools/fetch-schema.php $(tag)

fetch-wire-fixtures:
	php tools/fetch-wire-fixtures.php

ci: ci-stable

ci-stable: deps-stable cs phpstan tests deptrac check-generated

ci-lowest: deps-low cs phpstan tests deptrac check-generated
