"""Static inventory only: never reads .env, databases, credentials or file contents into reports."""
import collections
import pathlib
import re

root = pathlib.Path(__file__).resolve().parents[1]
areas = ['app', 'config', 'database', 'resources', 'routes', 'bootstrap', 'tests']
extensions = {'.php', '.js', '.ts', '.vue'}
patterns = {
    'setting': re.compile(r"\bsetting\(\s*['\"]([^'\"]+)['\"]"),
    'config': re.compile(r"\bconfig\(\s*['\"]([^'\"]+)['\"]"),
    'env': re.compile(r"\benv\(\s*['\"]([^'\"]+)['\"]"),
    'upload': re.compile(r'FileUpload::make\(|maxSize\(|maxFiles\(|acceptedFileTypes\(|UploadedFile|hasFile\('),
}
matches = {kind: collections.defaultdict(list) for kind in patterns}
module_counts = collections.Counter()
for area in areas:
    for path in (root / area).rglob('*'):
        if not path.is_file() or path.suffix not in extensions:
            continue
        rel = path.relative_to(root).as_posix()
        parts = path.relative_to(root).parts
        module_counts['/'.join(parts[:min(3, len(parts)-1)])] += 1
        for number, line in enumerate(path.read_text('utf-8', errors='replace').splitlines(), 1):
            for kind, pattern in patterns.items():
                for match in pattern.finditer(line):
                    key = match.group(1) if match.lastindex else match.group(0)
                    matches[kind][key].append(f'{rel}:{number}')

out = root / 'docs/audits'
out.mkdir(parents=True, exist_ok=True)
lines = ['# Settings: chỉ mục truy cập tĩnh', '',
         'Chỉ mục từ mã nguồn, không chứa giá trị DB hay secrets. Chỉ bắt literal; gọi động, writers, seed và alias cần đối chiếu thủ công. Một match không chứng minh chức năng hoạt động.', '']
for kind in ['setting', 'config', 'env', 'upload']:
    lines += [f'## {kind} — {len(matches[kind])} mẫu', '']
    for key, locations in sorted(matches[kind].items()):
        lines.append(f'- `{key}` ({len(locations)}): ' + ', '.join(f'`{loc}`' for loc in locations))
    lines.append('')
(out / 'settings-static-inventory.md').write_text('\n'.join(lines), encoding='utf-8')
lines = ['# Chỉ mục các vùng mã để kiểm toán', '',
         'Tập hợp theo đường dẫn thực; không đại diện cho kết luận sức khỏe hay phạm vi module nghiệp vụ. Mọi vùng chưa trace runtime là NOT_AUDITED.', '',
         '| Vùng | Số file | Trạng thái |', '|---|---:|---|']
for module, count in sorted(module_counts.items()):
    lines.append(f'| `{module}` | {count} | NOT_AUDITED |')
(out / 'system-module-inventory.md').write_text('\n'.join(lines)+'\n', encoding='utf-8')
print('files', sum(module_counts.values()), 'modules', len(module_counts),
      'literal settings', len(matches['setting']), 'config', len(matches['config']),
      'env', len(matches['env']), 'upload patterns', sum(map(len, matches['upload'].values())))
