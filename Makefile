# 3U developer tasks. Run `make` for the list.
#
# Getting a change onto a test server:
#   make deploy          build, upload, and install through Unraid's plugin manager
#   make deploy-payload  fast loop while editing: copy into RAM and verify
#
# The deploy targets read their SSH target from THREEU_DEPLOY_HOST
# or from the git-ignored .deploy.env (copy .deploy.env.example). See
# docs/deployment.md.
SHELL := /bin/bash
.SHELLFLAGS := -eu -o pipefail -c

PHP ?= tools/php
ARGS ?=

.PHONY: help all php test test-js lint build prepare-release deploy deploy-payload deploy-preview clean

help: ## list the targets
	@grep -hE '^[a-zA-Z][a-zA-Z-]*:.*## ' $(MAKEFILE_LIST) \
	  | awk 'BEGIN {FS = ":.*## "}; {printf "  make %-15s %s\n", $$1, $$2}'

all: lint test ## lint and test

# tools/php runs the machine's own PHP 8.4+ when there is one. Otherwise
# it needs the Debian copy, which tools/provision-php.sh unpacks once.
php:
	@$(PHP) -v >/dev/null 2>&1 || bash tools/provision-php.sh

test: php ## run the unit tests
	$(PHP) tests/run.php

# every harness runs, so one failure does not hide the next
test-js: ## run the JavaScript harnesses (needs node)
	@rc=0; for t in tests/js/*-test.js; do node "$$t" || rc=1; done; exit $$rc

lint: php ## run lint and the static checks
	$(PHP) tests/run.php --lint

build: php ## package into dist/ (version: the 3u.plg entity)
	bash build/build.sh

prepare-release: ## stamp the next version and add a CHANGES entry; push to master to publish
	bash build/prepare-release.sh $(ARGS)

deploy: php ## build, upload, and install the plugin on the test server
	bash tools/install.sh $(ARGS)

deploy-payload: ## fast loop: copy the plugin files into RAM only (no flash, no reinstall)
	bash tools/deploy.sh $(ARGS)

deploy-preview: ## show what `make deploy` would build, upload and install; change nothing
	bash tools/install.sh --dry-run $(ARGS)


clean: ## remove the build output
	rm -rf dist
