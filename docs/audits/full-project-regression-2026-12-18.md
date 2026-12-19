# FULL PROJECT REGRESSION AUDIT — 2026-12-18

Đối tượng đọc: kỹ thuật và người vận hành Local. Phạm vi: working tree hiện tại, MySQL Local và hai database kiểm thử cô lập. **RELEASE_READINESS: BLOCKED / PARTIAL. Không deploy, commit hoặc push.**

## BASELINE / GIT_STATE

- Branch: `fix/product-data-edit-workflow`; HEAD `cbcc8bfdc03f07911c2d6ad881edc2fedebd8977`; VERSION `1.33.25-rc.3`.
- Working tree có thay đổi có sẵn và nhiều file chưa tracked; giữ nguyên, không reset/stash. Bốn migration FAQ/HVAC cần được đưa vào release artifact nhưng hiện chưa commit.
- Không có staged diff/unpushed commit ở baseline so với upstream đã cấu hình; không fetch nên không chứng minh remote mới nhất.
- Danh sách file tracked/untracked và trạng thái được lưu riêng trong thư mục bằng chứng. Không quy toàn bộ dirty diff cho lượt khắc phục này.

## BACKUP_AND_RESTORE — PASS

Bằng chứng riêng tư ở `d:/laragon/backups/incident-20261218/`, ngoài repository/webroot; không upload hoặc đưa SQL dump vào Git.

- Backup: `local-before-recovery.sql`, 387194219 bytes.
- SHA256: `820a7860ce8cb41bb9aed56798129ab691fdafea66ebe3c0296b2ef4439d956d`.
- Restore vào database mới `dieuhoa_incident_upgrade_20261218`; xác minh đủ 102 bảng baseline và số dòng trước ghi migration.
- Không chạy reset/wipe/seed/rollback trên Local. Browser fixture có reset/seed nhưng chỉ trong file SQLite test riêng có guard.

## ROOT_CAUSE / SCHEMA_RECOVERY — PASS FOR REVIEWED MIGRATIONS

Code tham chiếu schema FAQ/HVAC mới trong khi bốn migration chưa chạy trên Local:

1. `2026_12_16_010000_create_hvac_catalogue_graph.php`.
2. `2026_12_16_010100_create_hvac_variant_groups.php`.
3. `2026_12_16_010200_create_hvac_exchange_packages.php`.
4. `2026_12_17_020000_add_faq_governance.php`.

Không có bằng chứng FAQ gây lỗi Catalogue; chúng là hai phần schema thiếu độc lập. Local, clone nâng cấp và MySQL sạch đều có 122 bảng/112 migration. Local và clone đã đối chiếu metadata: 1707 cột, 564 index entries, 151 FK entries trước reconcile ledger.

### Sự cố harness trong quá trình thực hiện — đã đối soát, không che giấu

Harness nâng cấp clone ban đầu sao chép connection config nhưng giữ `name=mysql`. Migrator dùng tên này nên DDL chạy lên Local trong khi ledger ghi ở clone. Backup/restore đã được xác minh trước thời điểm đó, nhưng trình tự clone-first dự kiến đã không được tuân thủ do lỗi harness.

Đã dừng ghi, kiểm tra dữ liệu, sửa connection name thành tên riêng và assert database/schema đích; xóa đúng bốn ledger row sai ở clone khi clone chưa có schema mới; chạy migration thật lên clone. Sau khi metadata Local/clone khớp đầy đủ mới bổ sung bốn migration record còn thiếu vào Local, không chạy lại DDL và không rollback dữ liệu. Ledger Local batch 36. Scripts/evidence riêng tư ghi lại quá trình này.

Metadata readiness sau đó được tối ưu từ 12 lần `hasTable` sang một lần lấy danh sách bảng **giới hạn schema hiện tại**, dùng tên không qualified. Không dùng bảng database khác để đạt readiness. Con số ban đầu 6874 bảng trong report clean là metadata cross-database, đã sửa thành 122 bằng truy vấn đúng database.

## DATA_INTEGRITY — PARTIAL

- Products 287; FAQs 148; faqables 148; Brands 56; Categories 22; Posts 10; Dealers 1.
- So sánh các cột gốc với snapshot: Product/FAQ/pivot/Brand/Post/Dealer không khác; một category khác `is_indexable` và `updated_at`. Chưa xác định nguồn ghi, không tự overwrite.
- Backfill clone rồi Local: chỉ `content_fingerprint` và `normalized_search_text`; 148 FAQ vẫn `needs_review`. Hash mọi cột còn lại và toàn bộ pivot giống trước/sau; lần chạy thứ hai idempotent.
- Không FAQ orphan theo `faq_id`.
- **144/144 pivot Product trỏ đến Product không tồn tại:** target ID 1321–3193 trong khi Products hiện có ID 650–938. Cùng hiện tượng ở clone được restore từ backup trước recovery, không phải dữ liệu mới bị xóa bởi migration. Giữ nguyên pivot, không đoán remapping. Bốn Post pivot có target tồn tại.
- Không tự gộp/xóa/duyệt FAQ. FAQ public rỗng sau enforcement là phù hợp quyết định bắt buộc review lại, không phải cho phép draft public để giữ số lượng.

## FAQ_CRUD_RESTORATION — PASS FOR TESTED CONTRACT

- Schema không tương thích: list legacy read-only; create/edit bị chặn trước khi build form; không tắt readiness guard.
- Tạo/sửa, duplicate-as-draft inactive, active/deactive, bulk active/deactive, bulk topic assignment, soft delete/restore.
- Cột answer preview, context/filter, topic/status/source/priority/version; modal revision history và provenance/evidence đã lưu; không gọi AI thật.
- Publish vẫn cần `faq.publish`, đúng version và evidence. Không bulk publish. Activate không publish. Force delete bị chặn.
- Public preview là hub search URL của FAQ đủ điều kiện, không phải permalink đảm bảo đúng một bản ghi; revision modal chưa có full diff.
- Registry đã có `faq.publish`; Local thiếu record permission. Đã tạo permission additive ở Local/clone, không tự cấp cho vai trò nào, không chạy seeder. Super-admin dùng gate hiện hữu.
- MySQL clone synthetic CRUD transaction: 9/9 checks PASS, rollback hoàn toàn; trước/sau 148 FAQ, 148 pivots, 0 revisions. Publication/RBAC Livewire được kiểm tra bằng fixtures SQLite, không phê duyệt FAQ thật để thử.

## FULL_REGRESSION — PASS WITH ONE SKIP / LIMITED COVERAGE

| Kiểm tra | Kết quả | Artifact riêng tư |
|---|---|---|
| PHPUnit toàn bộ | 948 test cases: 947 PASS, 1 SKIP, 5704 assertions; 302458 ms | `phpunit-full-final.xml`, `phpunit-full-final.txt` |
| Nhóm cuối sau schema-scoping | 35/35 PASS, 325 assertions | `phpunit-schema-scoped-final.txt` |
| MySQL upgrade snapshot | 4 migrations hoàn tất sau sửa harness; dữ liệu đối soát | `migration-*.json`, `schema-parity-before-ledger.json` |
| MySQL database mới trống | 112 migrations, 122 bảng, exit 0; không seed | `mysql-clean-migrate.json`, `.txt` |
| HTTP render MySQL clone | 29/29 HTTP 200, không redirect login; actor super-admin hiện có, transaction read-only | `mysql-smoke.json` |
| FAQ CRUD MySQL | 9/9 check, synthetic rows rollback | `mysql-faq-crud.json` |
| FAQ browser | 3/3 PASS, 42.2 s; 375/768/1024/1440/1920; keyboard/ARIA/race/history/schema/no-JS | `browser-faq-final.txt` |
| Vite build | PASS, 5.63 s | `build-final.txt` |
| Pint các file FAQ admin/test safety | PASS | terminal evidence |
| Git whitespace | `git diff --check` không lỗi; có warning CRLF→LF | terminal evidence |

Test skip: `Phase2CControlledDraftApplyTest::test_exact_read_only_selected_1239_payload_is_blocked_if_evidence_is_not_eligible`. Không tính skip là PASS.

Lượt PHPUnit đầu thất bại: assertion preview FAQ được sửa trong lúc agent còn hoạt động; rerun bản cuối FAQ đạt. Preflight Product thực sự vượt budget 22>12 do 12 truy vấn readiness metadata, không phải N+1 Product. Đã gom truy vấn; giữ nguyên budget test. Thử nghiệm tối ưu đầu có lỗi tên SQLite qualified, đã sửa và rerun đạt. Full suite chạy trước điều chỉnh schema-scoping cuối; nhóm 35 test và MySQL smoke đã rerun sau điều chỉnh cuối.

`Http::preventStrayRequests()` được thêm trong TestCase để chặn Laravel HTTP request chưa fake. Đây không phải network sandbox cho mọi thư viện/process. Không cố tình gọi paid provider, gửi mail thật hoặc khởi động worker/scheduler.

## MODULE_MATRIX

- Product: catalogue/category/PDP Product700 + admin list/edit render MySQL PASS; PHPUnit Product/HVAC workflows PASS.
- Content: blog index, FAQ admin CRUD và posts admin render PASS; không tuyên bố mọi editor/browser write flow đã test trên MySQL.
- Dealer: directory/admin render và module tests trong suite PASS; live map/provider không được xác minh.
- Sales: quote page/price list/calculator render và suite workflow tests PASS; không gửi lead thật từ Local.
- SEO/Marketing: sitemap/products sitemap/robots/feed render và admin SEO audit PASS; feed HTTP200 chỉ 256 bytes, không chứng minh sản phẩm đủ điều kiện Merchant hoặc external acceptance.
- System: settings admin render PASS, migration clean/upgrade/permission registration PASS; không thay worker desired state vận hành hoặc chạy queue.
- Browser toàn bộ admin, Product desktop/mobile, mọi role/permission tổ hợp, toàn bộ module CRUD MySQL: NOT_VERIFIED, không thay bằng HTTP302.

## FINDINGS

### INC-001
- SEVERITY: P0; FILE:LINE: `database/migrations/2026_12_16_010000_create_hvac_catalogue_graph.php:1`, `app/Services/Catalogue/HvacCatalogue.php:17`.
- ACTUAL: category/PDP truy vấn bảng HVAC chưa tồn tại.
- EXPECTED: schema bắt buộc khớp contract code.
- ROOT_CAUSE: migrations mới chưa áp dụng; không chứng minh liên quan FAQ.
- FIX: áp dụng bộ migration đã review, đối chiếu schema/ledger; giữ guard cho trạng thái chưa upgrade.
- TEST: MySQL upgrade/clean, Product700/category smoke, HVAC/missing-schema PHPUnit.
- RESULT: PASS cho schema và route được kiểm tra.

### INC-002
- SEVERITY: P0; FILE:LINE: `database/migrations/2026_12_17_020000_add_faq_governance.php:1`, `app/Filament/Resources/Faqs/FaqResource.php:1`.
- ACTUAL: FAQ thiếu topics/governance; form/list lỗi hoặc read-only.
- EXPECTED: CRUD khi schema tương thích, fail-safe khi chưa upgrade.
- ROOT_CAUSE: schema deployment mismatch.
- FIX: additive migration, không bypass readiness; phục hồi action qua service.
- TEST: Livewire FAQ + read-only legacy tests; MySQL admin render/CRUD.
- RESULT: PASS tested contracts; không auto-publish.

### INC-003
- SEVERITY: P1; FILE:LINE: `app/Services/Catalogue/HvacCatalogue.php:17`, `tests/Feature/ProductAiBulkWorkflowTest.php:43`.
- ACTUAL: 22 preflight queries > budget12.
- EXPECTED: bounded canonical state query count.
- ROOT_CAUSE: 12 lần schema table metadata lookup.
- FIX: một table listing theo current schema, không cache tĩnh qua database/test.
- TEST: preflight budget giữ nguyên; nhóm cuối35/35 và MySQL29/29.
- RESULT: PASS.

### INC-004
- SEVERITY: P1 DATA / PRE-EXISTING; FILE:LINE: `database/migrations/2026_05_04_070924_create_faqables_table.php:1` (polymorphic contract, không quy lỗi migration).
- ACTUAL: 144 Product pivots thiếu đích ở cả Local/snapshot.
- EXPECTED: mappings tới Product thực, hoặc review/remap có nguồn đối chiếu được duyệt.
- ROOT_CAUSE: ID mismatch có trước recovery; nguồn lịch sử cụ thể chưa xác minh.
- FIX: chưa remap; bảo toàn toàn bộ dữ liệu và lưu evidence.
- TEST: join trực tiếp MySQL clone/Local, ID ranges, pivot hashes.
- RESULT: FAIL / BLOCKER cho xác nhận FAQ product mappings toàn vẹn.

### INC-005
- SEVERITY: P1 OPERATIONAL; FILE:LINE: `config/permissions.php:379`.
- ACTUAL: registry có publish nhưng database thiếu permission.
- EXPECTED: quyền có thể quản trị, không editor tự được publish.
- ROOT_CAUSE: registry/DB permission chưa sync.
- FIX: insert permission còn thiếu, giữ nguyên role assignments.
- TEST: DB existence + role pivot count invariant; publication RBAC tests.
- RESULT: PASS registration; role assignment do operator quyết định, không tự mở quyền.

### INC-006
- SEVERITY: P1 EXECUTION INCIDENT; FILE:LINE: private `scripts/upgrade-reviewed.php:1` (không commit script chứa thông tin môi trường).
- ACTUAL: DDL Local/ledger clone vì copied config name=mysql.
- EXPECTED: clone-first cả DDL và ledger.
- ROOT_CAUSE: Laravel Migrator connection-name resolution.
- FIX: tên connection riêng, target assertions, corrected clone ledger then clone migration, full schema parity rồi reconcile Local ledger.
- TEST: metadata 1707/564/151, counts/hashes, migration status, subsequent clone-only scripts.
- RESULT: RECOVERED; chronology không đạt quy trình clone-first ban đầu, được ghi công khai.

### INC-007
- SEVERITY: P2 / UNRESOLVED; FILE:LINE: `app/Models/ProductCategory.php:51` (field contract only).
- ACTUAL: một dòng category khác snapshot ở is_indexable/updated_at.
- EXPECTED: mọi chênh lệch giải thích được.
- ROOT_CAUSE: chưa xác minh, không gán cho migration khi thiếu chứng cứ.
- FIX: không overwrite.
- TEST: original-column diff trước/sau recovery.
- RESULT: NOT_VERIFIED.

## PERFORMANCE / SECURITY / OPERATIONS — PARTIAL

- Smoke là sample tuần tự một process, cache array, không benchmark production/p95. Trang public có nhiều query metadata/settings; HTML admin Product/settings lớn. Không tuyên bố tối ưu toàn dự án.
- Không gọi GET mutation đã biết; compare fallback chỉ redirect. Route inventory không phải audit side-effect toàn bộ mọi controller.
- Không tổng kết raw log có cookie/PII; full log triage và security audit độc lập chưa hoàn tất.
- Readiness hiện kiểm tra sự tồn tại, không toàn bộ type/index contract mỗi request. Chưa có operational deploy gate command hoàn chỉnh cho mọi optional/required module.
- Variant/exchange consumer partial-migration compatibility chưa được chứng minh cho mọi đường chạy. Schema đầy đủ Local/clone đã đối chiếu nhưng không đồng nghĩa mọi rollout partial an toàn.

## RELEASE_READINESS — BLOCKED

Không đổi VERSION, không commit/push/deploy. Local P0 SQL500 được khắc phục trên các route đã đo và regression bắt buộc ở trên đã chạy. Tuy nhiên chưa đủ để tuyên bố audit toàn bộ project hoặc master FAQ hoàn tất:

- Legacy Product FAQ mappings thiếu đích chưa sửa có nguồn.
- Một category row diff chưa giải thích.
- Full admin/module browser write regression và performance/scaling MySQL1k/10k chưa có.
- Semantic Q&A default-OFF được yêu cầu nhưng chưa triển khai; external adapters/cache/index/outage/live integrations chưa hoàn tất theo master task.
- Toàn bộ source/migration dirty cần quy trình review/release artifact sau, không coi working tree test xanh là release đã phát hành.
- Remote/production schema parity không được truy cập/xác minh; không deploy Live.

## EVIDENCE_INVENTORY

Private directory chứa backup/restore metadata, schema-before/parity, migration/ledger chronology, backfill clone/Local hashes, permission/mapping check, MySQL clean/CRUD/smoke, PHPUnit JUnit/text, build/browser logs và `changed-tracked-files.txt`, `untracked-files.txt`, `git-status-current.txt`. Không đưa private evidence/SQL dump/credentials/cookies vào repository. Changed-file inventories là snapshot tại thời điểm ghi; báo cáo này và sửa tài liệu audit được tạo sau đó.
