_: list

## Config

PHPCS_CONFIG=tools/phpcs.xml
PHPSTAN_CONFIG=tools/phpstan.neon
PHPSTAN_BASELINE_CONFIG=tools/phpstan.baseline.neon
PHPUNIT_CONFIG=tools/phpunit.xml

SOURCES=$(wildcard src) tests

LINT_PHP ?= php7.4

PROFILE ?=
ifeq ($(PROFILE),)
VENDOR_DIR=vendor
PROFILE_ENV=
PROFILE_PHP=php
else
VENDOR_DIR=vendor-$(PROFILE)
PROFILE_ENV=COMPOSER=composer.$(PROFILE).json COMPOSER_VENDOR_DIR=$(VENDOR_DIR)
PROFILE_PHP=$(shell php tools/profile.php $(PROFILE) --php)
endif

## Install

update: ## Update PHP dependencies to the newest set composer.json allows
	$(PRE_PHP) "$(shell command -v composer)" update --no-interaction --no-progress --prefer-dist $(ARGS)

profile: ## Install a dependency profile of tools/profiles into vendor-<name> on its PHP: make profile PROFILE=php74|lowest|php74-lowest
	test -n "$(PROFILE)" || { echo "PROFILE is required, one of: $(basename $(notdir $(wildcard tools/profiles/*.json)))"; exit 1; }
	$(PRE_PHP) php tools/profile.php $(PROFILE)
	$(PROFILE_ENV) $(PRE_PHP) $(PROFILE_PHP) "$(shell command -v composer)" update --no-interaction --no-progress --prefer-dist $$(php tools/profile.php $(PROFILE) --flags) $(ARGS)

## QA

cs: ## Check PHP files coding style
	mkdir -p var/tools/PHP_CodeSniffer
	$(PRE_PHP) "vendor/bin/phpcs" $(SOURCES) --standard=$(PHPCS_CONFIG) --parallel=$(LOGICAL_CORES) $(ARGS)

csf: ## Fix PHP files coding style
	mkdir -p var/tools/PHP_CodeSniffer
	$(PRE_PHP) "vendor/bin/phpcbf" $(SOURCES) --standard=$(PHPCS_CONFIG) --parallel=$(LOGICAL_CORES) $(ARGS)

lint: ## Check src and tests parse on PHP 7.4, the oldest supported version: make lint LINT_PHP=php7.4
	find $(SOURCES) -path 'tests/*/Fixtures' -prune -o -name '*.php' -print0 | xargs -0 -n1 -P$(LOGICAL_CORES) $(LINT_PHP) -d display_errors=stderr -l > /dev/null

phpstan: ## Analyse code with PHPStan
	mkdir -p var/tools
	$(PRE_PHP) "vendor/bin/phpstan" analyse $(SOURCES) -c $(PHPSTAN_CONFIG) $(ARGS)

phpstan-baseline: ## Add PHPStan errors to baseline
	make phpstan ARGS="-b $(PHPSTAN_BASELINE_CONFIG)"

## Tests

.PHONY: tests
tests: ## Run all tests, spawned analyses included, with a dependency profile on its PHP: make tests [PROFILE=php74|lowest|php74-lowest]
	mkdir -p var/tools/PHPUnit var/tests
	$(PROFILE_ENV) $(PRE_PHP) $(PROFILE_PHP) tools/tests/run.php $(PROFILE_PHP) "$(VENDOR_DIR)/bin/paratest" -c $(PHPUNIT_CONFIG) --runner=WrapperRunner -p$(LOGICAL_CORES) --no-test-tokens $(ARGS)

tests-profiles: ## Run all tests with the newest and the lowest dependencies on PHP 8.4 and 7.4 (make profile PROFILE=… of each first)
	make tests
	make tests PROFILE=php74
	make tests PROFILE=lowest
	make tests PROFILE=php74-lowest

tests-tooling: ## Run the shell tests of the tooling in tools/ (make gates)
	tools/gates/tests.sh

shellcheck: ## Check the shell scripts in tools/
	shellcheck --severity=warning tools/gates/*.sh

## Gates

gates: ## Run every gate (or the set SET=<name>) on the committed HEAD and record the results in var/gates/<tree>: make gates [SET=local] [ALLOW_DIRTY=1] [REUSE=0] [ONLY_MISSING=1]
	GATES_SET=$(SET) ALLOW_DIRTY=$(ALLOW_DIRTY) REUSE=$(REUSE) ONLY_MISSING=$(ONLY_MISSING) tools/gates/gates.sh run

gates-missing: ## Run only the gates (of the set SET=<name>) the record of HEAD lacks, failed or stale and record them
	GATES_SET=$(SET) ALLOW_DIRTY=$(ALLOW_DIRTY) REUSE=$(REUSE) ONLY_MISSING=1 tools/gates/gates.sh run

gates-check: ## Check the record of HEAD (or REV=<rev>) is complete and green, for every gate or the set SET=<name>: make gates-check [REV=<rev>] [SET=local]
	GATES_SET=$(SET) tools/gates/gates.sh check $(REV)

## Utilities

.SILENT: $(shell grep -h -E '^[a-zA-Z0-9_-]+:.*?$$' $(MAKEFILE_LIST) | sort -u | awk 'BEGIN {FS = ":.*?"}; {printf "%s ", $$1}')

list:
	awk 'BEGIN {FS = ":.*##"; printf "Usage:\n  make \033[36m<target>\033[0m\n"}'
	@max_len=0; \
	for target in $$(grep -h -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "} {print $$1}'); do \
		len=$${#target}; \
		if [ $$len -gt $$max_len ]; then \
			max_len=$$len; \
		fi \
	done; \
	awk -v max_len=$$max_len 'BEGIN {FS = ":.*?## "; last_section=""} \
	/^## /{last_section=sprintf("\n\033[1m%s\033[0m", substr($$0, 4)); next} \
	/^[a-zA-Z0-9_-]+:.*?## /{if (last_section != "") { printf "%s\n", last_section; last_section=""; } printf "  \033[36m%-*s\033[0m %s\n", max_len + 1, $$1, $$2}' $(MAKEFILE_LIST)

PRE_PHP=XDEBUG_MODE=off


LOGICAL_CORES=$(shell nproc || sysctl -n hw.logicalcpu || wmic cpu get NumberOfLogicalProcessors || echo 4)
