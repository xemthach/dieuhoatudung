"""Independent, read-only comparison of the module's three exchange formats."""
import csv
import hashlib
import json
import sys
import zipfile
from pathlib import Path
from xml.etree import ElementTree as ET

root = Path(sys.argv[1])
types = ('sources', 'models', 'statements', 'pages')
expected = json.loads((root / 'catalogue-dossier-v1.json').read_text(encoding='utf-8'))
actual_csv = {kind: [] for kind in types}
with (root / 'catalogue-dossier-v1.csv').open(encoding='utf-8-sig', newline='') as stream:
    for row in csv.DictReader(stream):
        if row['record_type'] != 'manifest':
            actual_csv[row['record_type']].append(json.loads(row['payload_json']))

ns = {'s': 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'}
actual_xlsx = {}
with zipfile.ZipFile(root / 'catalogue-dossier-v1.xlsx') as book:
    strings = [''.join(si.itertext()) for si in ET.fromstring(book.read('xl/sharedStrings.xml')).findall('s:si', ns)]
    for index, kind in enumerate(types, 1):
        sheet = ET.fromstring(book.read(f'xl/worksheets/sheet{index}.xml'))
        records = []
        for row in sheet.findall('s:sheetData/s:row', ns)[1:]:
            cells = row.findall('s:c', ns)
            assert len(cells) == 1
            cell = cells[0]
            assert cell.find('s:f', ns) is None, 'Formula found'
            value = cell.find('s:v', ns).text
            records.append(json.loads(strings[int(value)] if cell.get('t') == 's' else value))
        actual_xlsx[kind] = records

for kind in types:
    assert expected[kind] == actual_csv[kind] == actual_xlsx[kind], f'Content differs: {kind}'
result = {'status': 'PASS', 'comparison': 'all record fields, arrays, nulls, types and order',
          'counts': {kind: len(expected[kind]) for kind in types},
          'files': {suffix: hashlib.sha256((root / f'catalogue-dossier-v1.{suffix}').read_bytes()).hexdigest()
                    for suffix in ('csv', 'xlsx', 'json')}}
print(json.dumps(result, indent=2))
