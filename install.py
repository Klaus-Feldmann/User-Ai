"""Install a clean local User AI adapter; keep old installations untouched."""
import argparse
import getpass
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parent
REQUIRED = ('UAI_ACTION_URL', 'UAI_REST_URL', 'UAI_CLIENT_ID', 'UAI_EXPECTED_ACTOR_ID')
OPTIONAL = ('UAI_CLIENT_SECRET', 'UAI_APP_LOCALE', 'UAI_APPROVAL_APP_BUNDLE')


def validate(settings):
    for key in REQUIRED:
        if not isinstance(settings.get(key), str) or not settings[key].strip():
            raise ValueError('Missing configuration: ' + key)
    urls = [urlsplit(settings[k]) for k in REQUIRED[:2]]
    for url in urls:
        if url.scheme != 'https' or not url.hostname or url.username or url.password or url.query or url.fragment:
            raise ValueError('Use fixed HTTPS Action and REST API endpoints without credentials, query or fragment.')
    if (urls[0].hostname, urls[0].port or 443) != (urls[1].hostname, urls[1].port or 443):
        raise ValueError('The Action and REST API must belong to the same wiki origin.')
    actor = settings['UAI_EXPECTED_ACTOR_ID']
    if not re.fullmatch(r'[1-9][0-9]*', actor) or int(actor) > 9007199254740991:
        raise ValueError('The assigned assistant account ID must be a positive numeric MediaWiki user ID.')


def configured_settings(previous):
    if previous:
        config = json.loads((previous / 'private' / 'connection.json').read_text(encoding='utf-8'))
        # Import configuration only, not executable launchers, old tools, tokens or order files.
        settings = {}
        for key in REQUIRED + OPTIONAL:
            value = config.get(key, config.get('SAI_' + key[4:]))
            if isinstance(value, (str, int)) and not isinstance(value, bool):
                settings[key] = str(value)
        return settings
    settings = {
        'UAI_ACTION_URL': input('Wiki Action API (HTTPS): ').strip(),
        'UAI_REST_URL': input('Wiki REST API (HTTPS): ').strip(),
        'UAI_CLIENT_ID': input('OAuth client ID: ').strip(),
        'UAI_EXPECTED_ACTOR_ID': input('Assistant MediaWiki user ID: ').strip(),
    }
    secret = getpass.getpass('Optional OAuth client secret: ')
    if secret:
        settings['UAI_CLIENT_SECRET'] = secret
    return settings


def connector_config(old, name, target, node, replace):
    # Only replace an ordinary, explicitly named connector stanza. Refuse ambiguous
    # layouts rather than guessing how to edit arbitrary TOML or multiline values.
    section = 'mcp_servers.' + name
    header = '[' + section + ']'
    lines = old.splitlines(keepends=True)
    sections = []
    for i, line in enumerate(lines):
        m = re.fullmatch(r'\s*\[([^\[\]]+)\]\s*(?:#.*)?', line.rstrip('\r\n'))
        if m:
            raw = m.group(1).strip()
            normalized = re.sub(r'''[\s"']''', '', raw)
            if normalized == section or normalized.startswith(section + '.'):
                if raw != normalized:
                    raise ValueError('Quoted or nonstandard existing connector stanza: edit it manually first.')
                sections.append(i)
        elif re.match(r'^\s*\[', line) and section in line:
            raise ValueError('Unsupported connector stanza: edit it manually first.')
        elif re.match(r'^\s*mcp_servers\s*=', line):
            raise ValueError('Inline mcp_servers table: edit the connector configuration manually first.')
    if sections and not replace:
        raise ValueError('Connector already exists; use --replace-connector or select a new connector name.')
    if len([i for i in sections if lines[i].strip().split('#',1)[0].strip()==header]) > 1:
        raise ValueError('Duplicate connector definition.')
    remove = set()
    for start in sections:
        end = next((i for i in range(start+1,len(lines)) if re.match(r'^\s*\[',lines[i])),len(lines))
        # Multiline strings/arrays in a connector can make textual range selection ambiguous.
        if any('"""' in l or "'''" in l for l in lines[start:end]):
            raise ValueError('Complex connector stanza: edit it manually first.')
        remove.update(range(start,end))
    rest = ''.join(line for i,line in enumerate(lines) if i not in remove)
    entry = (header + '\ncommand = ' + json.dumps(node) + '\nargs = [' +
             json.dumps(str(target/'launch.mjs')) + ']\ncwd = ' + json.dumps(str(target)) + '\n')
    return rest.rstrip() + '\n\n' + entry


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--target', type=Path, default=Path.home()/'Applications'/'UserAI')
    parser.add_argument('--previous', type=Path, help='Explicitly import configuration from an old installation; retain its files untouched.')
    parser.add_argument('--codex-config', type=Path, default=Path.home()/'.codex'/'config.toml')
    parser.add_argument('--connector', default='userai')
    parser.add_argument('--replace-connector', action='store_true', help='Replace the selected old connector stanza, not any other connector.')
    parser.add_argument('--allow-page-writes', action='store_true', help='Expose wiki-approved order operations (default: read-only).')
    args = parser.parse_args()
    os.umask(0o077)
    target = args.target.expanduser().absolute()
    cfg = args.codex_config.expanduser().absolute()
    if not re.fullmatch(r'[A-Za-z0-9_-]+', args.connector):
        raise ValueError('Invalid connector name.')
    if target.exists() or target.is_symlink():
        raise ValueError('Choose an unused target directory; keep the old installation as a backup.')
    if cfg.is_symlink():
        raise ValueError('Use the actual Codex config path, not a symlink.')
    node = shutil.which('node')
    if not node or int(subprocess.check_output([node,'-p','process.versions.node.split(".")[0]'])) < 22 or not shutil.which('npm'):
        raise ValueError('Node.js 22+ and npm are required.')
    previous = args.previous.expanduser().absolute() if args.previous else None
    settings = configured_settings(previous)
    validate(settings)
    settings['UAI_OAUTH_DIR'] = str(target/'private'/'oauth')
    settings['UAI_ALLOW_PAGE_WRITES'] = '1' if args.allow_page_writes else '0'
    existed = cfg.exists()
    old = cfg.read_text(encoding='utf-8') if existed else ''
    updated = connector_config(old,args.connector,target,node,args.replace_connector)
    target.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=target.parent) as tmp:
        stage = Path(tmp)/'install'
        shutil.copytree(ROOT/'server',stage/'server',ignore=shutil.ignore_patterns('node_modules','private','__pycache__','.DS_Store'))
        shutil.copy2(ROOT/'launch.mjs',stage/'launch.mjs')
        private = stage/'private'
        private.mkdir()
        (private/'oauth').mkdir()
        (private/'connection.json').write_text(json.dumps(settings,indent=2)+'\n',encoding='utf-8')
        subprocess.run(['npm','ci','--prefer-offline','--no-audit','--no-fund'],cwd=stage/'server',check=True)
        subprocess.run([node,'--check',str(stage/'launch.mjs')],check=True)
        cfg.parent.mkdir(parents=True,exist_ok=True)
        with tempfile.NamedTemporaryFile(dir=cfg.parent,mode='w',encoding='utf-8',delete=False) as f:
            f.write(updated)
        try:
            if cfg.is_symlink() or cfg.exists()!=existed or (cfg.read_text(encoding='utf-8') if existed else '')!=old:
                raise ValueError('Codex configuration changed during installation; retry safely.')
            if target.exists() or target.is_symlink():
                raise ValueError('Target appeared during installation; choose a different directory.')
            if existed:
                with tempfile.NamedTemporaryFile(prefix='config.before-userai-',dir=cfg.parent,mode='w',encoding='utf-8',delete=False) as backup:
                    backup.write(old)
                print('Previous connector configuration saved at:',backup.name)
            stage.rename(target)
            try:
                os.replace(f.name,cfg)
            except OSError:
                target.rename(stage)
                raise
        finally:
            Path(f.name).unlink(missing_ok=True)
    print('User AI adapter installed:',target)
    print('Restart the client and run uai-connect; authorize the account again. The previous installation is untouched.')


if __name__ == '__main__':
    try:
        main()
    except (ValueError,OSError,subprocess.CalledProcessError) as error:
        # Do not echo configuration or upstream data containing credentials.
        raise SystemExit('Installation stopped: ' + (str(error) if isinstance(error,ValueError) and not isinstance(error,json.JSONDecodeError) else type(error).__name__))
