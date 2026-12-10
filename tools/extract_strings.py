"""Extrai as strings traduzíveis (__('...', 'tonerqr')) e gera locales/tonerqr.pot.

Uso (na raiz do plugin): python tools/extract_strings.py
Os arquivos pt_BR.po e en_GB.po são mantidos à mão; use msgmerge para atualizá-los.
"""
import glob
import re

ROOT_GLOBS = ['src/*.php', 'front/*.php', 'ajax/*.php', 'templates/*.twig', 'setup.php', 'hook.php']
PATTERNS = [
    re.compile(r"__\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'tonerqr'"),
    re.compile(r'__\(\s*"((?:[^"\\]|\\.)*)"\s*,\s*' + r"'tonerqr'"),
]


def extract():
    found = {}
    for pattern in ROOT_GLOBS:
        for path in sorted(glob.glob(pattern)):
            text = open(path, encoding='utf-8').read()
            for rx in PATTERNS:
                for m in rx.finditer(text):
                    msgid = m.group(1).replace("\\'", "'").replace('\\"', '"')
                    found.setdefault(msgid, path.replace('\\', '/'))
    return found


def po_escape(s):
    return s.replace('\\', '\\\\').replace('"', '\\"').replace('\n', '\\n')


def main():
    found = extract()
    lines = [
        '# Strings do plugin tonerqr',
        'msgid ""',
        'msgstr ""',
        '"Project-Id-Version: tonerqr\\n"',
        '"Content-Type: text/plain; charset=UTF-8\\n"',
        '"Content-Transfer-Encoding: 8bit\\n"',
        '',
    ]
    for msgid, src in found.items():
        lines += ['#: ' + src, 'msgid "%s"' % po_escape(msgid), 'msgstr ""', '']
    with open('locales/tonerqr.pot', 'w', encoding='utf-8', newline='\n') as fh:
        fh.write('\n'.join(lines))
    print(len(found), 'strings')


if __name__ == '__main__':
    main()
