# BookingCheck — release packaging for Nextcloud App Store
# Usage: make verify-store && make release  then  make sign  (with your key/cert)

app_name = bookingcheck
build_dir = build
release_dir = $(build_dir)/release
archive_path = $(release_dir)/$(app_name).tar.gz

# Files/dirs to exclude from release archive (store and security)
# README.md, CHANGELOG.md, LICENSE, AUTHORS, SECURITY.md are included (required by store)
release_exclude = \
	--exclude='.git' \
	--exclude='.github' \
	--exclude='./.cursor' \
	--exclude='./.gitignore' \
	--exclude='./build' \
	--exclude='node_modules' \
	--exclude='./vendor' \
	--exclude='./tests' \
	--exclude='./e2e' \
	--exclude='./docs' \
	--exclude='./test-results' \
	--exclude='./playwright-report' \
	--exclude='./playwright.config.js' \
	--exclude='./vitest.config.js' \
	--exclude='./package.json' \
	--exclude='./package-lock.json' \
	--exclude='./phpunit.xml' \
	--exclude='./phpunit.integration.xml' \
	--exclude='phpstan.neon*' \
	--exclude='./phpstan-bootstrap.php' \
	--exclude='./stubs' \
	--exclude='infection*.json5' \
	--exclude='./.phpunit.result.cache' \
	--exclude='./.phpunit.cache' \
	--exclude='./.eslintcache'

.PHONY: verify-release verify-release-assets release sign clean verify-store

# Store pre-flight: info.xml well-formed + every screenshot URL maps to a
# committed local PNG under screenshots/appstore/.
verify-store:
	php scripts/verify-store-screenshots.php --skip-http

release: clean
	@mkdir -p $(release_dir)
	@tar --mode='u+rwX,go+rX,go-w' --owner=0 --group=0 --numeric-owner -czf $(release_dir)/$(app_name).tar.gz \
		$(release_exclude) \
		--exclude='Makefile' \
		--transform 's,^\.,$(app_name),' \
		.
	@echo "Created $(release_dir)/$(app_name).tar.gz"
	@echo "Add appinfo/signature.json with: make sign"
	@bash ../../../scripts/add-app-tree-manifest.sh . $(release_dir)/$(app_name).tar.gz

sign:
	@echo "Sign the app with: php /path/to/nextcloud/occ integrity:sign-app --privateKey=... --certificate=... --path=$(CURDIR)"
	@test -f appinfo/signature.json && echo "appinfo/signature.json already exists." || true

clean:
	@rm -rf $(build_dir)

verify-release:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@if tar -tzf $(archive_path) | grep -Eq '^$(app_name)/(\.cursor|\.eslintcache|\.git|\.github|\.gitignore|\.phpunit\.cache|\.phpunit\.result\.cache|build|docs|e2e|package-lock\.json|package\.json|phpstan-bootstrap\.php|phpunit\.integration\.xml|phpunit\.xml|playwright-report|playwright\.config\.js|stubs|test-results|tests|vendor|vitest\.config\.js|node_modules)/'; then \
		echo "Error: release archive contains forbidden development paths"; \
		tar -tzf $(archive_path) | grep -E '^$(app_name)/(\.cursor|\.eslintcache|\.git|\.github|\.gitignore|\.phpunit\.cache|\.phpunit\.result\.cache|build|docs|e2e|package-lock\.json|package\.json|phpstan-bootstrap\.php|phpunit\.integration\.xml|phpunit\.xml|playwright-report|playwright\.config\.js|stubs|test-results|tests|vendor|vitest\.config\.js|node_modules)/' || true; \
		exit 1; \
	fi
	@echo "Release archive layout looks clean."

verify-release-assets:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@listing=$$(mktemp) && \
		trap 'rm -f "$$listing"' EXIT && \
		tar -tzf $(archive_path) | sed 's#^$(app_name)/##' | sort > "$$listing" && \
		missing=$$(for d in */; do \
			d=$${d%/}; \
			case "$$d" in \
				.cursor|.eslintcache|.git|.github|.gitignore|.phpunit.cache|.phpunit.result.cache|build|docs|e2e|node_modules|package-lock.json|package.json|phpstan-bootstrap.php|phpunit.integration.xml|phpunit.xml|playwright-report|playwright.config.js|stubs|test-results|tests|vendor|vitest.config.js|node_modules*) continue ;; \
			esac; \
			find "$$d" -type f -not -path '*/node_modules/*' -not -path '*/.git/*' -not -name 'phpstan.neon*' -not -name 'infection*.json5'; \
		done | sort | while IFS= read -r f; do grep -qxF "$$f" "$$listing" || echo "$$f"; done) && \
		if [ -n "$$missing" ]; then \
			echo "Error: release archive is missing runtime files:"; \
			echo "$$missing"; \
			exit 1; \
		fi && \
		echo "Every runtime file is present in the archive."
