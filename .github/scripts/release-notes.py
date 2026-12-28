"""Prints the CHANGELOG.md section of a version, e.g. "## [0.1.0] - 2027-01-10" or "## 0.1.0".
Exits with an error when the section is missing or empty.
Usage: python3 .github/scripts/release-notes.py 0.1.0"""
import os
import re
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))

version = sys.argv[1] if len(sys.argv) > 1 else ''
text = open(os.path.join(ROOT, 'CHANGELOG.md'), encoding='utf-8').read()
heading = re.compile(r'^## \[?v?' + re.escape(version) + r'\]?(\s|$)', re.M)
match = heading.search(text)

if not version or not match:
    sys.exit(f'CHANGELOG.md has no section "## [{version}]". Add it before releasing.')

rest = text[match.end():]
end = re.search(r'^## ', rest, re.M)
notes = rest[:end.start() if end else len(rest)]
# Drop the rest of the heading line (a date) and the link references at the bottom.
notes = notes.split('\n', 1)[1] if '\n' in notes else ''
notes = re.sub(r'^\[[^\]]+\]: \S+\s*$', '', notes, flags=re.M).strip()

if not notes:
    sys.exit(f'The CHANGELOG.md section for {version} is empty.')

print(notes)
