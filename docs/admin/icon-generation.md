# Icon generation — operator guide

Every package in the monorepo ships a sticker icon. The GPU pipeline that
makes them lives in `scripts/generate_icons.py`; this page is the operator's
runbook for it — how to run it, where its outputs land, and which CI leg
watches it.

## Two modes

### 1. FLUX generation (needs a CUDA GPU)

The default mode loads a FLUX diffusion pipeline via `diffusers` (auto-
downloads the model weights on first run), renders a 1024×1024 kawaii
sticker per subject in the script's `SUBJECTS` map, Lanczos-resizes to the
final edge, and writes it out.

```sh
pip install -r scripts/requirements.txt        # torch/diffusers stack, pinned

python scripts/generate_icons.py                          # schnell (default, ungated)
python scripts/generate_icons.py --model dev              # gated: needs HF_TOKEN + license acceptance
python scripts/generate_icons.py --only sugar-toast       # a subset of slugs
python scripts/generate_icons.py --skip-existing          # leave present icons alone
python scripts/generate_icons.py --parallel-gpus 4        # one pipeline per GPU
python scripts/generate_icons.py --seed 42                # deterministic base seed
python scripts/generate_icons.py --size 512               # final edge (default 240)
python scripts/generate_icons.py --dtype fp16             # bf16 (default) or fp16
python scripts/generate_icons.py --cpu-offload            # trade speed for VRAM
python scripts/generate_icons.py --dry-run                # print the plan, generate nothing
```

Docker is the supported alternative (`scripts/Dockerfile`):

```sh
docker build -t sugar-icons scripts/
docker run --rm --gpus all -v "$PWD":/repo \
    -e HF_TOKEN="$HF_TOKEN" -e HF_HOME=/repo/.cache/huggingface \
    sugar-icons python /repo/scripts/generate_icons.py --parallel-gpus 4
```

### 2. Offline badges (no GPU, no network)

`--badges` renders a deterministic Pillow monogram per slug — the
`Candy-`/`Sugar-` prefix selects a hue family and a SHA-256 of the slug tail
jitters within it. Use it to backfill a real icon for a lib still awaiting
bespoke kawaii art. Badge mode accepts slugs outside `SUBJECTS`:

```sh
python scripts/generate_icons.py --badges --only sugar-newlib
```

Same flags apply where meaningful (`--only`, `--skip-existing`, `--size`).

## Where outputs land

`repo_targets()` writes each icon to **all three** locations:

| Location | Role |
|---|---|
| `media/icons/<slug>.png` | canonical catalog copy (composer/package metadata, badges) |
| `docs/img/icons/<slug>.png` | site copy hotlinked by `docs/index.html` and the lib pages |
| `<slug>/.assets/icon.png` | the lib's own asset — written only when `<slug>/` exists at the repo root |

The script derives its repo root from its own path
(`Path(__file__).resolve().parent.parent`), so a copy run from a scratch
tree writes only into that tree.

## The CI leg

The GPU path cannot run in CI, and until now nothing ran the generator at
all: `tools/check-docs-assets.php` polices icon *existence* and site parity
(`media/icons/` ↔ `docs/img/icons/` must be the same set, every site icon
needs a catalog page) but never executes the pipeline — a generator broken
on import or missing a write target rode green.

`tools/tests/GenerateIconsSubprocessTest.php` closes that gap. It runs in
the `tools-guards` job of `.github/workflows/ci.yml` (the same
`phpunit --no-configuration tools/tests/` leg as every other root guard)
and witnesses:

- **usage/argparse drift** — every flag `argparse` defines must be named in
  the module docstring (runs everywhere, no Python needed);
- **dry-run** — the generator imports and plans cleanly, and the plan names
  all three output locations (designed-skip when `python3` is absent);
- **determinism** — one badge regenerated twice yields byte-identical PNGs
  and all three targets are written (designed-skip when Python or Pillow is
  absent).

Regeneration happens only inside a throwaway fixture directory the test
builds and removes; no test run ever rewrites a committed icon. When you
*do* regenerate icons for real on a GPU box, the committed `.png` changes
are yours to stage — CI will not make them for you.
