# Unraid Plugins

Community plugins for Unraid. Each plugin persists its runtime and user data on
your USB flash under `/boot/config/plugins/<name>/persist` and restores ramdisk
symlinks at boot via `/boot/config/go`.

| Plugin | What it does | Docs |
|---|---|---|
| **Claude Code** | Anthropic's terminal coding agent | [claude-code/README.md](claude-code/README.md) |
| **Hermes Agent** | Nous Research AI agent (v1.x) | [hermes-agent/README.md](hermes-agent/README.md) |

## Install

**Claude Code** (needs ~300 MB free on `/boot`):

```
https://raw.githubusercontent.com/qubex22/unraid-plugins/main/claude-code/claude-code.plg
```

**Hermes Agent** (needs ~8 GiB free on `/boot` for a fresh install; updates need
at least 1.5 GiB free):

```
https://raw.githubusercontent.com/qubex22/unraid-plugins/refs/heads/main/hermes-agent/hermes-agent.plg
```

After installing the Hermes Agent plugin, open **Settings → Utilities → Hermes
Agent** and click **Install Hermes Agent** (see [its README](hermes-agent/README.md)
for WebGUI features, gateway/profiles, uninstall backups and troubleshooting).

## Repository layout

```
claude-code/     Claude Code plugin (.plg + embedded WebGUI package)
hermes-agent/    Hermes Agent plugin (scripts/, webgui/, build.php + generated artifacts)
```

## License

MIT (see [LICENSE](LICENSE)). Claude Code and Hermes Agent are subject to their
own upstream terms.
