# Roadmap

Pending work, ordered. Released history lives in [CHANGELOG.md](CHANGELOG.md); a delivered entry
is **removed** by the pull request that delivers it, not annotated as done.

## Planned

1. **Statements against MariaDB and PostgreSQL in CI** (#30). The cases join the `database` group
   and read their DSNs from the environment, and the `php-database` variant runs them, as
   rak200/workflow's
   [RFC 0001](https://github.com/rak200/workflow/blob/master/docs/proposals/0001-databases-in-the-pipeline.md)
   decided. Waits on the variant's release.
