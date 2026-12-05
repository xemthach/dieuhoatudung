"""Inventory candidate AI call sites and denial conditions. No runtime mutations."""
import csv
import re
from pathlib import Path

root = Path(__file__).resolve().parents[1]
rows = []
pattern = re.compile(r'AIManager|AISeoContentGenerator|AIContentGovernance|AiGuardPolicy|SingleOperatorControlledRolloutPolicy|ProductAiGenerationReadiness|ProductAiApplyReadiness|GenerateBlogDraftJob|AiProductContentSingleJob|AiProductContentBatchJob|BulkFieldRetryService|PostAiWorkflowService|AdminContentAutomation::aiAction')
guard = re.compile(r'throw new|abort|->authorize\(|->visible\(|->disabled\(|return false|BLOCK|FORBIDDEN|DENIED|NOT_READY')
for path in sorted((root / 'app').rglob('*.php')):
    text = path.read_text('utf8')
    if not pattern.search(text) and '/Services/AI/' not in path.as_posix():
        continue
    for number, line in enumerate(text.splitlines(), 1):
        kinds = []
        if pattern.search(line):
            kinds.append('AI_CALL_SITE')
        if guard.search(line):
            kinds.append('DECISION_CANDIDATE')
        for kind in kinds:
            rows.append([path.relative_to(root).as_posix(), number, kind, line.strip(), 'NEEDS_BEHAVIOR_TRACE'])
out = root / 'docs/audits/ai-entrypoints-candidates.csv'
with out.open('w', encoding='utf-8-sig', newline='') as stream:
    writer = csv.writer(stream)
    writer.writerow(['file', 'line', 'kind', 'code', 'audit_status'])
    writer.writerows(rows)
print(f'{len(rows)} candidate call/decision sites in {len({row[0] for row in rows})} files')
