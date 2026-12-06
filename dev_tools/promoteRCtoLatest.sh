#!/bin/bash

printf '%s\n' 'Direct RC promotion is disabled because it bypasses release checks.' \
    'Follow docs/RELEASING.md for the checked release procedure using dev_tools/buildRcDetached.sh.' >&2
exit 1
