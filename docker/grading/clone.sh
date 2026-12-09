#!/bin/sh
set -eu
export GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_TERMINAL_PROMPT=0
git -c protocol.allow=never -c protocol.https.allow=always \
    -c http.followRedirects=false -c credential.helper= -c http.extraHeader= \
    -c core.hooksPath=/dev/null -c protocol.file.allow=never -c protocol.ext.allow=never \
    clone --quiet --depth=1 --single-branch --no-tags --no-recurse-submodules \
    --template= --config core.hooksPath=/dev/null -- "$1" /workspace/source
git -C /workspace/source rev-parse HEAD
rm -rf /workspace/source/.git
size=$(du -sb /workspace/source | cut -f1)
if [ "$size" -gt "$2" ]; then
    echo 'SOURCE_SIZE_LIMIT' >&2
    exit 70
fi
