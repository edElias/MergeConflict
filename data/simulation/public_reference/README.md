# Public reference data (MER-62)

This folder is for public municipal records used to inform the Cedar Hollow simulation.
It is kept apart from the simulated history (`../cedar_hollow/`) and from the 2026
importer fixtures (`../../seed/cedar_hollow/`), so real and simulated figures never mix.

**Nothing is bundled here yet.** Dataset version 1.0.0 was generated offline, and none
of its amounts, rates, or seasonal patterns came from a public source. They are
assumptions about a fictional small city, listed in `../cedar_hollow/README.md` and
`../cedar_hollow/manifest.json`. Don't cite them as real city figures.

ADR-008 considered using public records (Mesa) directly and chose a simulated city
"informed by public data", because public municipal data is mostly annual or lacks cash
settlement dates. If public data is added later to calibrate the simulation:

- put each source in its own subfolder with the original file, unchanged;
- record its publisher, URL, retrieval date, license, and what it was used for;
- bump the simulation's dataset version and say which settings it changed.
