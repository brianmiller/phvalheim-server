#!/bin/bash

printf "%s\n" "This Docker Hub helper is retired because it bypassed release checks." \
    "Maintainers should follow docs/RELEASING.md and use dev_tools/buildRcDetached.sh." >&2
exit 1
