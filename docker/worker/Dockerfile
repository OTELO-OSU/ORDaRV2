ARG BASE_IMAGE=ordarv2-php:latest
FROM ${BASE_IMAGE}
CMD ["php", "-d", "memory_limit=512M", "bin/console", "messenger:consume", \
     "async_datacite", "async_mail", "async_notify", "async_index", \
     "--memory-limit=256M", "-vv"]