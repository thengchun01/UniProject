# Before developing UniProject

1. Read the [project guide](../AGENTS.md) for architecture, roles and development conventions. Some sections describe version 0.3.6. Check the current branch before relying on an implementation detail.
2. Read the relevant entries in the [feature requirements](../function.md). Use the [stakeholder notes](stakeholder_requirements_notes.md) for business context and the [original stakeholder responses](../stakeholder.md) when you need the exact wording. A requested feature may still be pending.
3. For interface work, read the [UniProject style guide](../.opencode/skills/psm-web-style/SKILL.md) and the installed [UI UX Pro Max guide](../.opencode/skills/ui-ux-pro-max/SKILL.md). Use the project guide for Tasto’s theme and existing components. Use UI UX Pro Max for layout, interaction, accessibility and responsive behavior.
4. Open the implementation and the topic notes below before making changes.

| Working on | Additional reading |
|---|---|
| Scheduling, fees or commission | [Schedule and transactions](schedule_transactions_notes.md) |
| Queries or schema changes | [Database review notes](database_review_notes.md) and the current [SQL files](../database/) |
| MIDI input or playback | [MIDI manager notes](midi_manager_notes.md) |
| A regression | [Issue history](../issue.md), including previously resolved problems |

## Finding a skill

The installed UI UX Pro Max guide and its supporting files live together in [its package directory](../.opencode/skills/ui-ux-pro-max/). Its upstream project is [nextlevelbuilder/ui-ux-pro-max-skill](https://github.com/nextlevelbuilder/ui-ux-pro-max-skill). Use the installed copy when working on this branch.

For specialist tasks, browse the [OpenCode skills](../.opencode/skills/) or the [agent skills](../.agents/skills/). For example, the [design system guide](../.opencode/skills/design-system/SKILL.md) covers shared tokens and component states. Choose skills by task rather than applying every visual style to the same page.

## Maintaining the guide

Keep new feature requests in `function.md`, stakeholder source material in `stakeholder.md`, and implementation notes under `docs/`. Link new topic guides here. Keep skill instructions beside their scripts, templates and references so relative paths continue to work.
