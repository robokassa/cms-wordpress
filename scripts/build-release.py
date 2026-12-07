import argparse
import hashlib
import pathlib
import re
import subprocess
import zipfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
ROOT_FILES = {'LICENSE.txt', 'composer.json', 'readme.txt', 'uninstall.php', 'wp_robokassa.php'}
DIRECTORIES = {'classes', 'includes', 'templates', 'assets', 'images', 'certificates', 'languages'}

parser = argparse.ArgumentParser()
parser.add_argument('--revision')
parser.add_argument('--slug', default='robokassa')
parser.add_argument('--output')
args = parser.parse_args()
if not re.fullmatch(r'[a-z0-9-]+', args.slug):
    parser.error('invalid plugin slug')

def read(path):
    if args.revision:
        return subprocess.check_output(['git', 'show', f'{args.revision}:{path}'], cwd=ROOT)
    return (ROOT / path).read_bytes()

if args.revision:
    paths = subprocess.check_output(['git', 'ls-tree', '-r', '--name-only', args.revision], cwd=ROOT, text=True).splitlines()
else:
    paths = [str(p.relative_to(ROOT)) for p in ROOT.iterdir() if p.is_file()]
    for directory in DIRECTORIES:
        if (ROOT / directory).exists():
            paths.extend(str(p.relative_to(ROOT)) for p in (ROOT / directory).rglob('*') if p.is_file())
selected = sorted(path for path in set(paths) if (
    path in ROOT_FILES
    or (args.revision and ('/' not in path and path.endswith('.php') or path == 'blocks.js'))
    or path.split('/')[0] in DIRECTORIES
) and not path.lower().endswith(('.md', '.mdx', '.markdown'))
    and not any(part.startswith('.') for part in pathlib.PurePosixPath(path).parts))
version = re.search(rb'^\s*\*\s*Version:\s*(\S+)', read('wp_robokassa.php'), re.M).group(1).decode()
output = pathlib.Path(args.output) if args.output else ROOT / 'artifacts' / f'robokassa-{version}.zip'
output.parent.mkdir(parents=True, exist_ok=True)
with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
    for path in selected:
        info = zipfile.ZipInfo(f'{args.slug}/{path}', date_time=(1980, 1, 1, 0, 0, 0))
        info.external_attr = 0o100644 << 16
        info.compress_type = zipfile.ZIP_DEFLATED
        archive.writestr(info, read(path))
    info = zipfile.ZipInfo(f'{args.slug}/data/currencies.json', date_time=(1980, 1, 1, 0, 0, 0))
    info.external_attr = 0o100644 << 16
    info.compress_type = zipfile.ZIP_DEFLATED
    archive.writestr(info, b'{}\n')
with zipfile.ZipFile(output) as archive:
    required = {'wp_robokassa.php', 'data/currencies.json'}
    if args.revision:
        required.update({'checkout-block.php', 'blocks.js'})
    else:
        required.update({'includes/class-wc-robokassa-blocks.php', 'assets/js/robokassa-blocks.js', 'assets/js/robokassa-checkout.js'})
    missing = required - {name.removeprefix(f'{args.slug}/') for name in archive.namelist()}
    if missing:
        raise RuntimeError(f'missing release assets: {sorted(missing)}')
    if archive.read(f'{args.slug}/data/currencies.json') != b'{}\n':
        raise RuntimeError('release contains merchant-specific currency cache')
print(f'{output}: sha256 {hashlib.sha256(output.read_bytes()).hexdigest()}')
