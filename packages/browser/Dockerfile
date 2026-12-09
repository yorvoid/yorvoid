# The browser client's toolchain: Node, and ps, which Stryker uses to stop test runs.
FROM node:26.14.0-slim@sha256:0266f6c9d930c7e62881a56f737231ea23fc02b0e96703da0784a09032f71389

RUN apt-get update \
	&& apt-get install -y --no-install-recommends procps \
	&& rm -rf /var/lib/apt/lists/*
