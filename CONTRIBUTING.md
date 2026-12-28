# Contributor notes

Coordinate changes with a maintainer before submitting code. Work on a branch and use an isolated database. Keep changes to the standard source layout. Check language parity and both mobile and desktop presentation.

Run PHP lint on changed PHP files and node --check on changed JavaScript. Test installation, login, role boundaries, device pairing and backups with simulated data when affected. Do not commit generated site data.

The release manifest is a baseline for packaged files. A mismatch after an intentional edit is expected. Review changes and update the release manifest at packaging time. Never suppress a mismatch on a deployed system by overwriting checksums from that installation.

## Licensing

Submit only code you have permission to contribute under AGPL-3.0-only. Identify third-party code and preserve its notices. Record the date and nature of modifications when distributing a modified version.
