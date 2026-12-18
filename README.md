# Unraid Plugins

Community plugins for Unraid. Claude Code persists its runtime and user data on
your USB flash under `/boot/config/plugins/<name>/persist` and restores ramdisk
symlinks at boot via `/boot/config/go`. Hermes Agent is a tiny persistence shim for a
native Hermes install (no WebGUI, no installer/updater — Hermes updates itself).

| Plugin | What it does | Docs |
|---|---|---|
| **Claude Code** | Anthropic's terminal coding agent | [claude-code/README.md](claude-code/README.md) |
| **Hermes Agent** | persistence shim for native Hermes Agent (v1.x) | [hermes-agent/README.md](hermes-agent/README.md) |

## Install

**Claude Code** (needs ~300 MB free on `/boot`):

```
https://raw.githubusercontent.com/qubex22/unraid-plugins/main/claude-code/claude-code.plg
```

**Hermes Agent** (persistence shim; Hermes itself is installed natively — see
[its README](hermes-agent/README.md)):

```
https://raw.githubusercontent.com/qubex22/unraid-plugins/refs/heads/main/hermes-agent/hermes-agent.plg
```

After installing the Hermes Agent plugin there is nothing in Settings → Utilities: run the
official Hermes installer once (see [its README](hermes-agent/README.md)), then `hermes update`
handles all future updates natively.

## Repository layout

```
claude-code/     Claude Code plugin (.plg + embedded WebGUI package)
hermes-agent/    Hermes Agent persistence shim (scripts/, build.php + generated .plg)
```

## License

MIT (see [LICENSE](LICENSE)). Claude Code and Hermes Agent are subject to their
own upstream terms.
