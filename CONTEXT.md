# Catalogue HVAC

## Language

**Product item** — Một mặt hàng có danh tính thương mại riêng, chẳng hạn dàn lạnh, bộ điều khiển, máy lọc hoặc dịch vụ lắp đặt.

**Hệ thống** — Tổ hợp kỹ thuật được xác định bằng danh sách thiết bị và điều kiện vận hành. Tổ hợp có thể có công suất hoặc hiệu năng được công bố cho toàn hệ thống.

**Bộ bán** — Mặt hàng thương mại gồm một số mặt hàng với số lượng xác định. Bộ bán có giá và phạm vi bảo hành riêng.

**Quan hệ tương thích** — Tuyên bố có hướng giữa hai model trong một thị trường. Tài liệu chính hãng và vị trí trích dẫn xác định phạm vi của tuyên bố.

**Bao gồm** — Thành phần thuộc phạm vi giao hàng của mặt hàng hoặc bộ đang xem.

**Bắt buộc mua riêng** — Thành phần cần để vận hành cấu hình nhưng nằm ngoài phạm vi giao hàng.

**Bắt buộc theo điều kiện** — Thành phần chỉ cần khi chọn một thiết bị hoặc cấu hình cụ thể, chẳng hạn bộ nhận tín hiệu đi với một bộ điều khiển được chọn.

**Chủ thể thông số** — Mặt hàng hoặc tổ hợp kỹ thuật mà tài liệu công bố thông số cho.

**Biến thể** — Phiên bản của cùng loại mặt hàng, phân biệt qua thuộc tính được xác định như màu sắc hoặc kích cỡ.

**Ứng viên** — Phân loại hoặc bằng chứng chưa được xác minh cho đúng model và thị trường.

## Relationships

- Một **Hệ thống** có thể được cung cấp qua nhiều **Bộ bán**.
- Một **Bộ bán** tham chiếu các **Product item** và số lượng của từng mặt hàng.
- Một **Product item** có thể có nhiều **Quan hệ tương thích** theo hướng và theo thị trường.
- Một thông số có một **Chủ thể thông số**. CADR thuộc máy lọc được đo, công suất tổ hợp thuộc cấu hình được thử, kích thước mặt nạ thuộc model mặt nạ.

## Flagged ambiguities

- “Bộ máy” có thể chỉ **Hệ thống** hoặc **Bộ bán**. Cần xác định ngữ cảnh khi ghi nhận hiệu năng hoặc giá.
- “Remote đi kèm” cần phân biệt **Bao gồm** với việc remote có thể điều khiển một model.
- “Lọc không khí” có thể là chức năng của điều hòa hoặc là họ sản phẩm máy lọc độc lập.
