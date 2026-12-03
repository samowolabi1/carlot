"""Prints each role's findings as one GitHub annotation (readable through the API) and to the log."""
import glob, os, subprocess, sys
d = os.environ.get('AUDIT_DIR', 'storage/ui-audit')
here = os.path.dirname(os.path.abspath(__file__))
for f in sorted(glob.glob(f'{d}/report3-*.json')):
    role = os.path.basename(f)[8:-5]
    text = subprocess.run([sys.executable, f'{here}/summarise.py', f], capture_output=True, text=True).stdout.strip() or 'No findings.'
    print(f'===== {role}\n{text}')
    body = text[:60000].replace('%', '%25').replace('\r', '').replace('\n', '%0A')
    print(f'::notice title=UI audit: {role}::{body}')
