# Roadmap: `puzzlesoft/laravel-global-search`

Status: **phases 01 and 02 are completed and accepted, including the audit (02A), the corrections (02B) and their independent check (02C). Phase 03 is not authorized.** Every phase needs its own authorization.

Related: [compatibility matrix](COMPATIBILITY-MATRIX.md) · [testing](TESTING.md)

## Phases

| Phase | Objective | State |
|---|---|---|
| 01 | Compatibility audit | Completed and accepted |
| 02 | Testing infrastructure, CI and repository cleanup | Completed and accepted |
| 02A | Independent audit of the testing infrastructure | Completed: accepted with conditions |
| 02B | Corrections from the audit | Completed and accepted |
| 02C | Independent check of the corrections | Completed and accepted |
| 03 | Security design and implementation | Not authorized |
| 03A | Independent security audit | Not authorized |
| 04 | Official Livewire 4 compatibility and initialization fixes | Not authorized |
| 04A | Independent compatibility and regression audit | Not authorized |
| 05 | Performance and user experience improvements | Not authorized |
| 05A | Performance and regression validation | Not authorized |
| 06 | Integration and validation in real applications, including Safari on a physical iPhone | Not authorized |
| 07 | Final audit, release preparation and publication | Not authorized |
| 08 | Compatibility with Livewire's CSP-safe mode | Not authorized |

## Conditions for later phases

- **Phase 04:** Livewire 4 is supported only when the input always gets the focus after PHP opens the search (GS-16). The same cause affects other ways of opening, also with Livewire 3 (GS-18).
- **Phase 05:** includes GS-15 and GS-17 (low severity: an error of Alpine in the console when the search closes and opens again within one frame).
- **Phase 04** also includes GS-18 (medium severity), with GS-16.
- **After the first successful run on GitHub:** evaluate shorter CI modes, for example quick, full and experimental. Until then every run uses the complete matrix.
- **Before a release:** evaluate the minimum versions of Laravel and Livewire again. Some versions that the manifest accepts have published security advisories.

## Releases

- No intermediate release is planned. Each one needs the owner's approval.
- The next version number follows Semantic Versioning and is chosen in phase 07.
- Until then, 1.0.4 is the published version. It supports Livewire 3.
