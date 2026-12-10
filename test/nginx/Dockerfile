FROM debian:trixie-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx openssl php-cli curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*
ENTRYPOINT ["/usr/bin/php", "/repo/test/nginx/test_nginx.php"]
