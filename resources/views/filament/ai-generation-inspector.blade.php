<section class="space-y-3">
    <p>{{ $decision['decision'] === 'ALLOW' ? 'Có thể tạo bản nháp.' : 'Chưa thể tạo bản nháp.' }}</p>
    @foreach ($decision['blockers'] as $blocker)
        <div>
            <strong>{{ $loop->first ? 'Điều kiện chặn đầu tiên' : 'Điều kiện tiếp theo' }}</strong>
            <p>{{ $blocker['message'] }} <code>{{ $blocker['code'] }}</code></p>
            <p>{{ match ($blocker['next_action']) {
                'CONTACT_ROLLOUT_OWNER' => 'Liên hệ người quản lý rollout để kiểm tra phân công và cấu hình.',
                'REQUEST_GENERATE_PERMISSION' => 'Yêu cầu người quản lý kiểm tra quyền tạo bản nháp.',
                'VIEW_AI_STATUS' => 'Xem heartbeat và khả năng nhận việc ở trang vận hành AI.',
                'CONFIGURE_PROVIDER' => 'Yêu cầu người quản lý kiểm tra cấu hình provider.',
                'VIEW_EXISTING_DRAFT' => 'Mở bản nháp hoặc công việc hiện tại của sản phẩm.',
                default => 'Kiểm tra hồ sơ và lịch sử AI của sản phẩm.',
            } }}</p>
        </div>
    @endforeach
    <p class="text-sm">{{ $decision['permission'] }} · {{ $decision['policy_version'] }}</p>
</section>
