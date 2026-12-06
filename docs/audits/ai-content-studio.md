# AI Content Studio — audit, implementation và evidence

**Cập nhật candidate:** code được review trên nhánh `release/v1.33.25-rc.1`. Kết quả chốt và giới hạn triển khai được ghi tại [release report](../release/v1.33.25-rc.1.md); số liệu theo các lần chạy bên dưới được giữ để phân biệt lịch sử. Agent chưa deploy Live.

Ngày làm việc: 06-12-2026 (Asia/Bangkok). Baseline `main`, v1.33.24, `2bfac49e530d3abef5856665b1bbf54776840b71`; đã fetch và đối chiếu origin/main. Tài liệu này bổ sung kiến trúc tại `ai-governance-target-architecture.md`, không thay thế authority governance hiện có. Thay đổi đang ở working tree, chưa phải tag phát hành.

## Khảo sát và kế hoạch đã chốt

1. Giữ AIManager/AIProviderPool làm gateway và provider registry duy nhất.
2. Mở rộng Product draft/job và Blog AiContentJob hiện có; không thêm bảng draft/job hoặc state machine riêng.
3. Tách planning, structured sections, đối chiếu fact và chọn media thành các module nhỏ; chỉ các apply service hiện có được ghi Product/Post.
4. Bổ sung capability/routing và evidence vào các bảng đang có bằng nullable columns. Backup/restore thử trước migration Local.
5. Chọn ảnh dựa trên quan hệ Product + model/SKU/brand + vai trò dàn máy + quyền sử dụng + SHA-256. Không suy luận danh tính từ tên file hoặc LLM.
6. Kiểm thử service, HTTP giả, Livewire action, MySQL riêng, browser thực và bản sao source. Không gọi provider thật, không khởi động worker thật, không triển khai Live.

## Inventory chức năng hiện có

| Function | Entry point | Input / destination | Provider / model | Media / governance | Quyết định |
|---|---|---|---|---|---|
| Product generate/regenerate/single/bulk/retry | EditProduct, ListProducts, AiProductContentSingleJob, AiProductFieldRetryJob | Product + selected outputs → AiProductDraft → approved field apply | AIManager / AIProviderPool | AIContentGovernance, lifecycle, rollout, RBAC, stale hashes | REUSE; Studio nối vào AIProductContentSystem |
| Product AI form legacy | ProductForm generate_content / generate_seo | Form draft cũ | ProductAIContentService | Action đã hidden; generateContent ném lỗi yêu cầu canonical job | DEPRECATE; không bật lại |
| Blog generation | EditPost, CreatePost, AIContentJobs | Topic / keyword / audience / Product → AiContentJob → đúng Post | HVACSeoContentEngine → AIManager | PostAiWorkflowService, quyền actor tại worker, technical fact check | REUSE; thêm structured Studio branch |
| Brand / ProductCategory / Promotion AI | AdminContentAutomation::aiAction tại ba schema | Field đã chọn → form preview; lưu qua resource | AISeoContentGenerator → AIManager | Giới hạn field và create/edit permission | KEEP; không đổi thành hệ thống thứ hai |
| Dealer AI | DealerResource | Chưa thấy action hoặc content pipeline riêng | Không có | Không gắn Product catalogue guard vào Dealer | NOT_IMPLEMENTED; không nhận là đã có |
| Landing/Page AI | Các resource Page/Landing được scan | Chưa thấy entry point Studio được nối vào | Không có route Studio riêng | CMS hiện tại được giữ | NOT_IMPLEMENTED cho Studio |
| Standalone Gemini legacy | Services/Gemini/GeminiService | Không tìm thấy caller runtime trong app/routes | Settings Gemini cũ | Không được Studio gọi | DEPRECATE candidate; chưa xóa credentials/code |
| Media / CDN | MediaDiskService, R2ConnectionService, MediaFile | Local public hoặc R2 | Không cần LLM | UploadSettingService, MIME/size, URL resolver | REUSE |
| Image generation | AIManager::generateImage | Prompt minh họa → MediaFile → section image | OpenAI-compatible image transport, model từ registry | Budget, rights, byte validation, SHA, idempotency | ADD trong gateway hiện có; HTTP fake đã kiểm tra |
| Web research / image understanding / editing | Scan adapters và settings | Chưa có transport/content workflow tương ứng | Capability không được router chấp nhận | Không giả vờ text model đã đọc ảnh hoặc nghiên cứu web | NOT_IMPLEMENTED |
| Internal link / bài tương tự | InternalLinkSuggestionService::forContentDraft | Topic + Products → URL hiện có / bài published | Không gọi provider | Read-only, không tạo URL/Post mới | REUSE và mở rộng |

Inventory candidate tự động ở `ai-entrypoints-candidates.csv`: 598 call/decision candidates trong 78 files ở lần scan này. Dòng NEEDS_BEHAVIOR_TRACE là ứng viên, không phải chứng nhận đã trace runtime mọi nhánh. Số liệu này thay đổi khi code tiếp tục được sửa.

## Root causes đã khóa bằng regression

| ID | Nguyên nhân | Sửa | Kiểm chứng |
|---|---|---|---|
| STUDIO-01 | Select gửi Product ID dạng chuỗi; đối chiếu media dùng số và phép so sánh kiểu chặt | ContentTask chuẩn hóa scalar/ID; outline chuẩn hóa Product ID | ContentStudioTest và browser Blog save caption |
| STUDIO-02 | Nhánh Studio Blog bỏ qua AiGuardPolicy dù nhánh Blog thường có policy | Dùng chung applyGuardPolicy sau normalize | Test IGNORE rồi BLOCK, không retry provider để né rule |
| STUDIO-03 | Field Studio dehydrated(false) phù hợp Post form nhưng bị bỏ khỏi Product action data | make(true) cho action; Post giữ field ảo không ghi model | Browser Product generate thực có studio sections |
| STUDIO-04 | Approval mặc định nhận mọi field có trong response, kể cả output không yêu cầu | approvedFieldsForDraft giao với requested outputs; explicit submission cũng phải giao tập này | Test review/forged approval; browser giữ SEO/Merchant/FAQ/tags |
| STUDIO-05 | HTML patcher tách câu trên raw HTML, có thể xóa luôn đoạn hợp lệ cạnh claim bị loại | Xử lý block HTML trước khi loại câu và verify lại | Test thiếu fact vẫn giữ đoạn tư vấn; contradiction tiếp tục chặn |
| STUDIO-06 | Draft dài có thể gọi lại provider/ảnh khi retry cùng operation | Session lưu request hash/result; ảnh có request key + byte hash; khóa từng draft khi rewrite | Gateway reuse, changed payload rejection, lock test |
| STUDIO-07 | Regex href cũ chỉ bắt URL nguy hiểm có dấu nháy | DOM canonicalization cho anchor và img; Studio chỉ giữ URL public tồn tại | Test javascript unquoted/encoded, srcset/event removal |
| DEPLOY-01 | Hash JSON toàn row thay đổi khi migration chỉ thêm cột NULL | Capture danh sách cột trước upgrade, ký SHA-256 và đối chiếu chính các cột đó sau upgrade | DeploymentFingerprintTest: additive PASS, đổi giá trị cũ bị phát hiện |
| CATALOGUE-422 | Gọi liên kết candidate chưa xác minh trả abort422; UI vẫn cho chọn candidate | Loại unresolved_mention khỏi options, trả validation theo field, giữ kiểm tra provenance/quyền | CatalogueDossierReviewTest + catalogue-review.spec.ts |

## Hợp đồng nội dung và media

- Registry `config/ai-content.php` định nghĩa loại bài, intent, thao tác, văn phong và giới hạn. Form có preset ngắn; phần nâng cao thu gọn, không bắt wizard nhiều bước.
- ArticleComposer gọi planning trước writing, giới hạn 16 section, tối đa 6 Product, 4 ảnh, 16 media được chọn, 4.000 từ mục tiêu và giới hạn byte của mỗi request. Mỗi section giữ Product ID đã chốt.
- Context lấy từ AIContentGovernance/ProductTechnicalFactResolver. Source notes và existing content là thông tin chưa xác minh; không được biến thành fact kỹ thuật. Thiếu optional fact có thể loại câu chứa claim và giữ phần còn lại. Contradiction chưa được giải quyết vẫn chặn.
- ContentMediaResolver chỉ chọn ảnh có quyền owned/licensed, model/SKU/brand đúng, path còn trong main image/gallery, đúng indoor/outdoor/set và byte hash còn khớp. Ảnh generated chỉ là minh họa chung; không dùng thay ảnh model cụ thể. Caption ghi rõ ảnh AI.
- Media Library cho Super Admin đăng ký evidence cho ảnh đã có, ghi actor/thời gian/hash và audit event. Không tự giả định quyền sử dụng ảnh cũ. Vì vậy ảnh chưa review sẽ không được auto-pick; nội dung vẫn có thể tạo với image_status=unavailable.
- Ảnh được lưu bằng MediaDiskService/UploadSettingService hiện có. Không tải tự động URL ảnh do provider trả về, không crawl Google Images, không đổi bucket/CDN/keys. Không tự xóa media khi xóa/chỉnh section.
- Sửa từng section, đổi caption/alt/media và đổi thứ tự không gọi lại AI. Rewrite một section chỉ có một text request, giữ section khác và ảnh. Lưu chỉnh sửa làm mất trạng thái đã duyệt của Blog.
- Apply kiểm tra lại payload, Product evidence hash, media identity/rights/hash và target content hash. Product chỉ ghi các field nội dung được yêu cầu và được duyệt. Blog giữ Post ID/slug/status, không tự xuất bản.
- URL gợi ý là Product active hoặc Post published tới thời điểm hiện tại. Similar article là cảnh báo biên tập; không tự tạo URL mới. Duplicate detection của Product được giữ; chưa có semantic embedding index.

## Routing, usage và giới hạn thực tế

AUTO dùng availability, capability, priority/weight, context, usage limit và pricing đã khai báo; PREFERRED ưu tiên model kể cả nhóm fallback; MANUAL không đổi sang model khác. Chế độ viết dài/SEO/rewrite thêm capability tương ứng. Legacy provider có capabilities=NULL giữ khả năng text cũ; không tự coi là image/vision provider.

Tạo ảnh yêu cầu capability image_generation, adapter OpenAI-compatible, giá trần mỗi ảnh, ngân sách và quyền đầu ra đã được owner xác nhận. Base64/native response format và size là cấu hình model; không đoán transport theo tên model. Provider/model thực, token usage, kết quả các bước và budget_remaining được giữ trong session/draft/request logs. Studio giới hạn mỗi bước một attempt; queue retry dùng kết quả bước đã hoàn tất. Không fallback mù sang text-only.

USD là ước tính theo bảng giá do quản trị viên khai báo, không phải chứng nhận hóa đơn provider. Tác vụ bulk phải reserve token cho cả hai request theo byte ceiling trước khi chạy; budget thiếu sẽ dừng ở runtime contract. Chưa chứng nhận benchmark/concurrency nhiều provider thật, billing ảnh thật, hủy giữa hai request hoặc partial recovery sau sự cố mạng không xác định provider đã thu phí.

## Backup và Local migration

Đã chạy `scripts/verify_content_studio_upgrade.php --apply-local`: dump 391.270.329 byte, SHA-256 `cbc450a21cee8a1970f52c66a044a932679ceecccdce3b653dfda07b08235833`; restore DB riêng PASS, rehearsal PASS, Local migration PASS, parity 101 bảng cũ PASS, 378 Product. Proof và dump ở thư mục private `storage/app/private/content-studio-upgrade/20261205_185510_abb93e7a/`. Không commit dump/proof chứa dữ liệu. Tên thư mục dùng clock của PHP host; ngày báo cáo dùng timezone của người dùng.

Migration `2026_12_06_000001_add_ai_content_capabilities_and_media_evidence` thêm 5 nullable columns trên ai_providers/media_files/ai_generation_sessions; không backfill dữ liệu. Up có thể chạy lại sau DDL dở dang. Down từ chối xóa khi cột có evidence. Rollback code giữ schema additive, không rollback/drop dữ liệu AI.

## Verification

Log/artifacts ở `storage/framework/testing/`, không đưa session/login trace hoặc dữ liệu backup lên GitHub.

- Focused Studio: 18 tests / 88 assertions PASS trước bổ sung deploy fingerprint test.
- Product apply/regression: 71 tests / 326 assertions PASS ở lần ghi nhận trước các test bổ sung cuối.
- MySQL riêng: 106 tests / 411 assertions PASS; source Local unchanged. Không dùng Local làm DB test.
- DeploymentFingerprintTest: PASS, 3 assertions.
- Browser Blog: tạo bài + ảnh, sửa caption, rewrite một section, preview ở 375/768/1024/1440/1920, save/apply cùng draft Post PASS ở lần chạy riêng.
- Browser Product: generate image draft và apply content-only, identity/technical/SEO/Merchant/FAQ/tags preservation PASS ở lần chạy riêng.
- Vite build và view:cache PASS. Full suite, full browser run và fresh source clone đang được ghi nhận vào phần kết quả cuối; chưa tự coi PASS.

## Final status matrix

| Required field | Status | Evidence / test |
|---|---|---|
| AI_CONTENT_FUNCTIONS_FOUND | PARTIAL | Inventory trên + ai-entrypoints-candidates.csv; không biến static scan thành runtime certification |
| CONTENT_SERVICES_REUSED | PASS | AIManager, AIProviderPool, AIContentGovernance, ProductTechnicalFactResolver, PostAiWorkflowService, AIProductDraftApplyService, MediaDiskService, UploadSettingService |
| DUPLICATE_CONTENT_ENGINES | PASS cho Studio | Không có gateway/job/draft store mới; legacy candidates được ghi rõ, chưa xóa mù |
| PRODUCT_CONTEXT_RESOLVER | PASS | ArticleComposer::generate; per-section Product context, grounding tests |
| TEXT_MODEL_ROUTING | PASS với fake/mocked providers | ProviderCapabilities, AIProviderPool; manual/preferred/capability/budget tests |
| IMAGE_MODEL_ROUTING | PASS với HTTP fake | AIManager::generateImage; không downgrade sang text |
| IMAGE_GENERATION_SUPPORT | PARTIAL | Base64 OpenAI-compatible implemented + validated; provider thật chưa gọi |
| PRODUCT_IMAGE_MATCHING | PASS | ContentMediaResolver; brand/model/SKU/indoor/outdoor/comparison/hash tests |
| MEDIA_LIBRARY_INTEGRATION | PASS Local | ContentMediaLibrary register + audit; Livewire test |
| BLOG_GENERATION | PASS Local/fake | Existing Blog job, browser generate/edit/apply/reload |
| PRODUCT_INTRODUCTION | PASS Local/fake | Existing Product draft + selected fields apply; browser |
| SECTION_REGENERATION | PASS Local/fake | ContentDraftEditor::rewriteDraft; lock/single request/unchanged section tests |
| SEO_INTEGRATION | PASS Local | SEO metadata, requested output boundary, no slug/publish mutation |
| INTERNAL_LINKING | PASS deterministic | forContentDraft + public URL allowlist tests; relevance quality chưa đánh giá provider thật |
| AI_GOVERNANCE_COMPATIBILITY | PASS cho nhánh đã test | Optional IGNORE/BLOCK, hard contradictions, stale evidence, RBAC tests |
| DATA_PRESERVATION | PASS Local | Private restore/migration proof + field mutation tests |
| AUTOMATED_TESTS | IN_PROGRESS | Xem kết quả cuối thay vì suy luận từ focused PASS |
| BROWSER_E2E | PARTIAL | Hai luồng Studio riêng PASS; full browser run còn đang chạy |
| PRODUCTION_READINESS | NO | Chưa staging/provider thật/R2/CDN live; Dealer/Landing Studio, vision/research/editing và một số operational cases chưa triển khai/chứng nhận |

Không kết luận hoàn tất toàn bộ addendum hoặc toàn hệ thống AI chỉ từ khả năng tạo văn bản. Dùng `docs/deploy-content-studio.md` cho rehearsal của bản sắp phát hành, không lấy tag v1.33.24 để triển khai code Studio chưa được tag.
