#!/bin/sh
set -e

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then

	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	# Display information about the current project
	# Or about an error in project initialization
	php bin/console -V

	if grep -q ^DATABASE_URL= .env; then
		echo 'Waiting for database to be ready...'
		ATTEMPTS_LEFT_TO_REACH_DATABASE=60
		until [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
			if [ $? -eq 255 ]; then
				# If the Doctrine command exits with 255, an unrecoverable error occurred
				ATTEMPTS_LEFT_TO_REACH_DATABASE=0
				break
			fi
			sleep 1
			ATTEMPTS_LEFT_TO_REACH_DATABASE=$((ATTEMPTS_LEFT_TO_REACH_DATABASE - 1))
			echo "Still waiting for database to be ready... Or maybe the database is not reachable. $ATTEMPTS_LEFT_TO_REACH_DATABASE attempts left."
		done

		if [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ]; then
			echo 'The database is not up or not reachable:'
			echo "$DATABASE_ERROR"
			exit 1
		else
			echo 'The database is now ready and reachable'
		fi

		if [ "$(find ./migrations -iname '*.php' -print -quit)" ]; then
			# Not all-or-nothing: MariaDB commits around every DDL statement, so no migration is
			# transactional (config/packages/doctrine_migrations.yaml), and the option refuses them.
			php bin/console doctrine:migrations:migrate --no-interaction
		fi

		# The release tasks (`release_task`): the reset of December 2026 (step 9A.P), then the deletion of the
		# missions whose template is gone (step 10.P, after the reset, which leaves such missions). Each runs
		# once, at the first start after its deploy, in production only - never in development, test or CI.
		# Done, it does nothing; a failure is logged and the site starts all the same, the next start taking it
		# up again. The worker waits for this container to be healthy, so nothing scheduled runs beside them.
		if [ "$APP_ENV" = 'prod' ]; then
			php -d memory_limit=1G bin/console app:release:reset-dossiers --no-interaction \
				|| echo 'ERREUR : la remise à zéro des dossiers distribués a échoué (voir ci-dessus) ; le site démarre, elle reprendra au prochain démarrage.'
			php -d memory_limit=1G bin/console app:release:delete-orphan-missions --no-interaction \
				|| echo 'ERREUR : la suppression des missions orphelines a échoué (voir ci-dessus) ; le site démarre, elle reprendra au prochain démarrage.'
		fi

		# The company cases and the present versions of Vasseur and Trois Rivières installed in the common
		# library, once each (steps 9B.P and 12.4); the templates this release changed replaced, with their missions
		# and everything made from the former ones (step 14.3); the former versions of before 2026.12.23.5 deleted the
		# same way (step 9D.P), once the present ones are there; then the missions still missing. Minutes long - a
		# hundred PDFs, thirty answer keys played - so beside the site, never before it: started in the
		# background, only by the container that serves (`frankenphp`), at a low priority, one process after the
		# other so that each starts with its memory whole. Each template, each deletion, each mission is one
		# transaction: a container stopped meanwhile leaves it whole or none of it. Each command is tried three
		# times, a minute apart (Gotenberg starts at the same moment); then the next start takes it up again.
		# Everything done, they answer in a second.
		if [ "$APP_ENV" = 'prod' ] && [ "$1" = 'frankenphp' ]; then
			(
				for TASK in install-cases replace-templates delete-former-versions install-missions; do
					for ATTEMPT in 1 2 3; do
						if nice -n 10 php -d memory_limit=512M bin/console "app:release:$TASK" --no-interaction; then
							break
						fi
						echo "ERREUR : app:release:$TASK a échoué (essai $ATTEMPT sur 3, voir ci-dessus) ; le site n'en dépend pas, elle reprendra au prochain démarrage."
						if [ "$ATTEMPT" -lt 3 ]; then
							sleep 60
						fi
					done
				done
			) &
		fi
	fi

	echo 'PHP app ready!'
fi

exec docker-php-entrypoint "$@"
