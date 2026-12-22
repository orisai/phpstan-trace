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
	$(PROFILE_ENV) $(PRE_PHP) $(PROFILE_PHP) tools/tests/run.php "$(VENDOR_DIR)/phpstan/phpstan/phpstan.phar" $(PROFILE_PHP) "$(VENDOR_DIR)/bin/paratest" -c $(PHPUNIT_CONFIG) --runner=WrapperRunner -p$(LOGICAL_CORES) --no-test-tokens $(ARGS)

tests-releases: ## Check that no installed PHPStan or php-parser is newer than the newest release checked in docs/internals/supported-versions.md: make tests-releases [PROFILE=php74]
	make tests ARGS="tests/Releases $(ARGS)"

tests-profiles: ## Run all tests with the newest and the lowest dependencies on PHP 8.4 and 7.4 (make profile PROFILE=… of each first)
	make tests
	make tests PROFILE=php74
	make tests PROFILE=lowest
	make tests PROFILE=php74-lowest

tests-tooling: ## Run the tests of the tooling in tools/: make gates, the test runner and the text check
	tools/gates/tests.sh
	php tools/tests/tests.php
	php tools/text/tests/run.php

shellcheck: ## Check the shell scripts in tools/
	shellcheck --severity=warning tools/gates/*.sh

## Coverage

coverage: ## Run all tests with pcov, the processes they spawn included, into var/coverage/executed-<id>.json: make coverage [PROFILE=…] [COVERAGE_ID=…]
	rm -rf $(COVERAGE_DIR)/ini $(COVERAGE_DIR)/parts
	mkdir -p $(COVERAGE_DIR)/ini $(COVERAGE_DIR)/parts var/tools/PHPUnit var/tests
	$(PRE_PHP) $(PROFILE_PHP) tools/coverage/ini.php $(COVERAGE_DIR)/ini/coverage.ini
	$(PROFILE_ENV) COVERAGE_INI_DIR="$(CURDIR)/$(COVERAGE_DIR)/ini" COVERAGE_PARTS_DIR="$(CURDIR)/$(COVERAGE_DIR)/parts" $(PRE_PHP) $(PROFILE_PHP) tools/tests/run.php "$(VENDOR_DIR)/phpstan/phpstan/phpstan.phar" $(PROFILE_PHP) "$(VENDOR_DIR)/bin/paratest" -c $(PHPUNIT_CONFIG) --runner=WrapperRunner -p$(LOGICAL_CORES) --no-test-tokens $(ARGS)
	$(PRE_PHP) $(PROFILE_PHP) tools/coverage/collect.php $(COVERAGE_DIR)/parts $(COVERAGE_ID) $(COVERAGE_DIR)/executed-$(COVERAGE_ID).json
	rm -rf $(COVERAGE_DIR)/parts

coverage-check: ## Run make coverage on every profile of tools/coverage/config.json (make profile of each first), then make coverage-gaps: make coverage-check [COVERAGE_RUN=0] [BASE=<rev>]
	test "$(COVERAGE_RUN)" = 0 || for profile in $(COVERAGE_PROFILES); do \
		make coverage PROFILE=$$(test "$$profile" = default || echo "$$profile") || exit 1; \
	done
	make coverage-gaps

coverage-gaps: ## Check every uncovered gap of the merged COVERAGE_RUNS (default every profile's) is in the backlog tools/coverage/gaps.json, the backlog held to its version on BASE (default the merge base with origin/v1.x): [COVERAGE_SUMMARY=<markdown file>]
	git show "$(COVERAGE_BASE):tools/coverage/gaps.json" > $(COVERAGE_DIR)/gaps.base.json 2> /dev/null || rm -f $(COVERAGE_DIR)/gaps.base.json
	$(PRE_PHP) php tools/coverage/check.php check vendor --base=$(COVERAGE_DIR)/gaps.base.json $(if $(COVERAGE_SUMMARY),--summary=$(COVERAGE_SUMMARY)) $(COVERAGE_RUNS)

coverage-shrink: ## Check tools/coverage/gaps.json only shrinks against BASE (default the merge base with origin/v1.x), without coverage data
	git rev-parse -q --verify "$(COVERAGE_BASE)^{commit}" > /dev/null || { echo "No base revision \"$(COVERAGE_BASE)\" to hold the backlog to."; exit 1; }
	mkdir -p $(COVERAGE_DIR)
	git show "$(COVERAGE_BASE):tools/coverage/gaps.json" > $(COVERAGE_DIR)/gaps.base.json 2> /dev/null || rm -f $(COVERAGE_DIR)/gaps.base.json
	$(PRE_PHP) php tools/coverage/check.php shrink --base=$(COVERAGE_DIR)/gaps.base.json

coverage-report: ## Print the coverage of COVERAGE_RUNS per namespace, write the gaps with their classes to var/coverage/gaps.json, clover.xml and html/: [DEPENDENTS=<executed.json>,…]
	$(PRE_PHP) php tools/coverage/check.php report vendor --report=$(COVERAGE_DIR)/gaps.json --clover=$(COVERAGE_DIR)/clover.xml --html=$(COVERAGE_DIR)/html $(if $(DEPENDENTS),--dependents=$(DEPENDENTS)) $(COVERAGE_RUNS)

coverage-baseline: ## Rewrite tools/coverage/gaps.json to the gaps of COVERAGE_RUNS: classifications kept, new gaps unclassified, stale entries dropped
	$(PRE_PHP) php tools/coverage/check.php baseline vendor $(COVERAGE_RUNS)

tests-coverage-tool: ## Run the tests of tools/coverage
	$(PRE_PHP) php tools/coverage/tests/run.php vendor

## Text

text: ## Check comments and docs against the text rules, the baseline tools/text/baseline.json held to its version on BASE (default the merge base with origin/v1.x): make text [BASE=<rev>] [TEXT_PRIVATE_WORDS=<file>]
	mkdir -p var/text
	git show "$(COVERAGE_BASE):tools/text/baseline.json" > var/text/baseline.base.json 2> /dev/null || rm -f var/text/baseline.base.json
	$(PRE_PHP) php tools/text/check.php --base=var/text/baseline.base.json

text-baseline: ## Rewrite tools/text/baseline.json to the current violations
	$(PRE_PHP) php tools/text/check.php --baseline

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

COVERAGE_DIR=var/coverage
COVERAGE_ID ?= $(or $(PROFILE),default)
COVERAGE_PROFILES=$(shell php -r 'echo implode(" ", json_decode(file_get_contents("tools/coverage/config.json"), true)["profiles"]);')
COVERAGE_RUNS ?= $(foreach profile,$(COVERAGE_PROFILES),$(COVERAGE_DIR)/executed-$(profile).json)
COVERAGE_BASE=$(or $(filter-out 0000000000000000000000000000000000000000,$(BASE)),$(shell git merge-base HEAD origin/v1.x 2> /dev/null))

LOGICAL_CORES=$(shell nproc || sysctl -n hw.logicalcpu || wmic cpu get NumberOfLogicalProcessors || echo 4)
