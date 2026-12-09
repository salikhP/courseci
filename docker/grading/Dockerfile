FROM golang:1.27.4-bookworm@sha256:4fa7c968ba93f1635670522dbb01a2c78150443e1385746924566079f36570ea

RUN apt-get update && apt-get install --no-install-recommends --yes git ca-certificates \
    && rm -rf /var/lib/apt/lists/*
COPY docker/grading/clone.sh /usr/local/bin/courseci-clone
RUN chmod 0555 /usr/local/bin/courseci-clone
ENV HOME=/tmp GOTOOLCHAIN=local GOPROXY=off GOSUMDB=off CGO_ENABLED=0 \
    GOMAXPROCS=1 GOCACHE=/cache GOPATH=/tmp/gopath GOFLAGS=-mod=vendor
USER 65532:65532
WORKDIR /workspace/source
