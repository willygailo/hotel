FROM php:8.2-apache

# Install system dependencies, PHP extensions, and Edge Neural TTS runtime
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    unzip \
    python3 \
    python3-venv \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql mysqli zip \
    && python3 -m venv /opt/tts-venv \
    && /opt/tts-venv/bin/pip install --no-cache-dir edge-tts \
    && chmod -R a+rX /opt/tts-venv \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Enable Apache modules required for .htaccess, compression, and routing
RUN a2enmod rewrite headers expires deflate

# Copy project files to Apache web root
COPY . /var/www/html/

# Ensure necessary writable directories exist with correct permissions
RUN mkdir -p /var/www/html/uploads /var/www/html/logs /var/www/html/storage \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/uploads /var/www/html/logs /var/www/html/storage

# Install Composer production dependencies (e.g. PHPMailer)
RUN if [ -f /var/www/html/composer.json ]; then \
        php /var/www/html/composer.phar install --no-dev --optimize-autoloader --no-interaction; \
    fi

# Setup dynamic port entrypoint
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 80

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
