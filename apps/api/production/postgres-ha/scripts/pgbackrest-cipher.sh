#!/bin/sh
# Sourced by the scripts that run pgBackRest (`. pgbackrest-cipher.sh`).
#
# The encryption of the repository is optional: PGBACKREST_REPO1_CIPHER_TYPE
# (`none` by default, or `aes-256-cbc`) and PGBACKREST_REPO1_CIPHER_PASS are
# options pgBackRest reads from the environment, but an empty value is not a
# valid option for it. The compose always passes both variables; this file
# keeps them in the environment only when they mean something:
#
#   type none or empty   both unset (the repository is not encrypted)
#   type set, no pass    the script stops (a repository without its pass
#                        phrase would be unreadable)
#   type and pass set    both exported
#
# The cipher is chosen when the stanza is created: it cannot be added to,
# or removed from, a stanza that exists.

case "${PGBACKREST_REPO1_CIPHER_TYPE:-none}" in
  none | '')
    unset PGBACKREST_REPO1_CIPHER_TYPE PGBACKREST_REPO1_CIPHER_PASS
    ;;
  *)
    if [ -z "${PGBACKREST_REPO1_CIPHER_PASS:-}" ]; then
      echo "pgbackrest: PGBACKREST_REPO1_CIPHER_PASS is required when PGBACKREST_REPO1_CIPHER_TYPE is $PGBACKREST_REPO1_CIPHER_TYPE" >&2
      exit 1
    fi
    export PGBACKREST_REPO1_CIPHER_TYPE PGBACKREST_REPO1_CIPHER_PASS
    ;;
esac
