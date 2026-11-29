FROM php:8.3-apache

RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf

RUN a2enmod rewrite headers

# Debian-Default-Site deaktivieren, sonst ist sie (alphabetisch vor vhosts.conf)
# der Default-VHost und liefert fuer unbekannte Hosts 403 aus dem leeren /var/www/html
RUN a2dissite 000-default

COPY apache/vhosts.conf /etc/apache2/sites-enabled/vhosts.conf

COPY sites/hokata.de/  /var/www/hokata.de/
COPY sites/dlyx.io/    /var/www/dlyx.io/
COPY sites/playground.dlyx.io/    /var/www/playground.dlyx.io/
COPY sites/hdengine.io/ /var/www/hdengine.io/
COPY sites/parking/ /var/www/parking/
COPY sites/holyx.io/ /var/www/holyx.io/
COPY sites/tagmanagerserver.com/ /var/www/tagmanagerserver.com/
COPY sites/games/ /var/www/games/

RUN chown -R www-data:www-data /var/www/

EXPOSE 80
