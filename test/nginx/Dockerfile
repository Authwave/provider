FROM debian:trixie-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx openssl python3 \
    && rm -rf /var/lib/apt/lists/*
ENTRYPOINT ["/usr/bin/python3", "/repo/test/nginx/test_nginx.py"]
