# The official tirreno image (PHP 8.1, Apache), pinned to a release. The wrapper adds what
# Railway needs: the database schema and the first account created before the site opens, no
# installer, scheduled jobs that survive a restart, and a page that says what to fix instead
# of a crash loop.
FROM tirreno/tirreno:v1.0.0-alpha

COPY railway/ /opt/railway/

# The files that ship in assets/ are kept a second time, because the volume is mounted there.
# sensor/index.php is changed in one point (railway/patch-sensor.php): requests without a valid
# key are refused without storing them, so a stranger can't fill the database. The build stops
# when a new version no longer has the code this expects.
RUN set -eux; \
	chmod 0755 /opt/railway/entrypoint.sh; bash -n /opt/railway/entrypoint.sh; \
	for f in /opt/railway/*.php /opt/railway/web/*.php; do php -l "$f"; done; \
	php /opt/railway/patch-sensor.php /var/www/html/sensor/index.php; \
	php -l /var/www/html/sensor/index.php; \
	mv /var/www/html/install/install.sql /opt/railway/install.sql; \
	rm -rf /var/www/html/install /etc/cron.d/tirreno-cron; \
	crontab -r; \
	grep -q 'dshb_operators' /opt/railway/install.sql; \
	cp -a /var/www/html/assets /opt/railway/assets; \
	rm -f /opt/railway/assets/logs/*.log; \
	(cd /opt/railway/assets && find . -type f ! -path './logs/*' -exec sha256sum {} + > /opt/railway/assets.sums); \
	a2enmod headers remoteip; \
	cp /opt/railway/apache.conf /etc/apache2/sites-available/000-default.conf; \
	: > /etc/apache2/ports.conf; \
	mkdir -p /opt/railway/notice; \
	PORT=8080 WORKERS=5 APACHE_CONFDIR=/etc/apache2 bash -c '. /etc/apache2/envvars; apache2 -t; apache2 -t -D NOTICE'

ENV PORT=8080
EXPOSE 8080
STOPSIGNAL SIGTERM
ENTRYPOINT ["/opt/railway/entrypoint.sh"]
CMD []
