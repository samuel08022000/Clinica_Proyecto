FROM postgres:16-alpine

COPY docker/postgres/init/01-init-clinical.sh /docker-entrypoint-initdb.d/01-init-clinical.sh
RUN sed -i 's/\r$//' /docker-entrypoint-initdb.d/01-init-clinical.sh \
    && chmod +x /docker-entrypoint-initdb.d/01-init-clinical.sh
