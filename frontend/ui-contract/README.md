# Tools UI contract 0.2.0

`tokens.css` names existing styleguide chrome values. `shadcn.css` holds the theme
of stock shadcn-vue components (see below). The contract does not restyle project
components inside preview iframes. The receiving tool uses Tailwind 4 and imports
`tokens.css` after Tailwind. Its source scan includes its own Vue and JS files.

| Role | Utilities | Meaning |
| --- | --- | --- |
| Surface | `bg-ui-surface`, `text-ui-text` | Control background and primary text |
| Toolbar | `bg-ui-toolbar`, `min-h-ui-toolbar` | Stable shell toolbar |
| Border | `border-ui-border`, `ring-ui-border` | Panel and frame boundaries |
| Idle control | `text-ui-muted`, `border-ui-control-border` | Available, unselected control |
| Hover control | `hover:text-ui-text`, `hover:border-ui-control-hover-border` | Pointer feedback |
| Active control | `bg-ui-active-surface`, `text-ui-active-text` | Selected control |
| Focus | `focus-visible:outline-ui-focus` | Keyboard focus, with visible outline |
| Preview | `bg-ui-preview` | White document canvas in both shell themes |
| Geometry | `h-ui-control`, `rounded-ui-pill`, `rounded-ui-panel` | Existing control and frame dimensions |

The shell adds `.dark` to resolve dark values. Application code owns the light,
dark, and system preference, storage fallback, focus behavior, and semantics.
Text labels remain visible. A receiving tool defines its own diagnostic meanings.
A report class must not depend on a color token.

## The shadcn-vue theme

`shadcn.css` holds the theme of shadcn-vue under its own names (`--background`,
`--primary`, `--ring`, `--radius`), style `new-york-v4` with zinc colors. It is
for a receiver that uses stock components of shadcn-vue. The receiver imports it
after `tokens.css`. The `--ui-*` names keep their values, and both sets can stay
side by side while a tool moves from one to the other.

Import it only when the tool uses stock components. The file sets the steps `sm`
to `4xl` of the radius scale, so they change in the whole tool. The styleguide
does not import it yet.

The file holds no base layer. The receiver adds the one of shadcn-vue: the color
of a line and of an outline on each element, and the background and the text
color of the page. Without it a line of a stock component takes the text color.

Stock components use the `dark:` variant, which follows the system by default.
A receiver with its own theme switch sets it to the class of the contract, after
the import of Tailwind. Else these utilities and the colors can disagree.

```css
@custom-variant dark (&:where(.dark, .dark *));
```

The values are the stock values. Two differ: `--ring`, which `--sidebar-ring`
follows, and the light `--muted-foreground`. A stock control draws its focus ring
at half opacity, and WCAG 2.1 (1.4.11) asks for 3:1.

| Theme | Stock value | Contrast | Value here | Contrast |
| --- | --- | --- | --- | --- |
| Light, on white | zinc-400 | 1.55:1 | zinc-900 | 3.38:1 |
| Dark, on zinc-950 | zinc-500 | 1.84:1 | zinc-300 | 3.94:1 |

The stock `destructive` button and an invalid field draw their own ring from
`--destructive` and not from `--ring`. This table does not cover them.

Normal text needs 4.5:1 (WCAG 2.1, 1.4.3). The stock light `--muted-foreground`,
`oklch(0.552 0.016 285.938)`, has 4.39:1 on `--muted`, `--secondary` and
`--accent`, which share one value. The value here, with the lightness 0.54, has
4.61:1 on them and 5.08:1 on white. The dark value is the stock value, with
5.66:1.

The focused destructive item of a stock menu is not covered. It draws
`--destructive` on a 10% tint of the same color, with 3.99:1 in the light theme.

## Synchronization

Copy only `tokens.css`, `shadcn.css` and `contract.json` from one reviewed source commit.
Record the source repository, full commit, contract version, file hashes, and MIT
licence in receiver metadata. Include the licence in the receiving repository.
Do not copy catalog stores, routing, preview relays, or application state.

An update is an explicit PR in each receiver. Review local deviations before
copying. The receiver may keep an older contract. Neither installation nor the
running application fetches files from the other package.

`scripts/ui-contract.py` does the copy, from a styleguide checkout next to the
receiver:

```bash
git fetch origin
python3 scripts/ui-contract.py check --to ../test-kit/frontend/ui-contract
python3 scripts/ui-contract.py sync --to ../test-kit/frontend/ui-contract
```

`sync` copies `contract.json`, the files that it lists and the licence, writes
`provenance.json` and removes files that the contract dropped. It takes a commit
of `origin/main` only. The folder of the copy must have no uncommitted changes,
so git can restore everything. `sync` writes nothing when the copy or its record
differs from the recorded commit, when the receiver lists local changes, or when
the contract changed without a higher version. `check` writes nothing at all. An
older version passes; the output names the newer one.

The source commit belongs in receiver metadata, not in this source manifest.
This avoids a self-referencing commit hash. Build distributions independently.

## Verification

Pills, the viewport toolbar, and comparison frames exercise this first contract.
Browser checks verify resolved light/dark and hover colors, focus, geometry,
preview isolation, and responsive overflow. Existing component and browser
suites continue to verify behavior. Expand the contract only with an adopted use.
