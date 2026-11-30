# Bulk delete buttons on admin tables — design

## Intent

AdminDelete satu per satu pada tabel Pesanan, Kurir, dan Pengiriman melelahkan. Tambah satu tombol "Hapus Semua" di setiap tabel agar admin menghapus banyak data dalam satu aksi.

## Goals

- Tombol "Hapus Semua" tersedia di `/admin/orders`, `/admin/couriers`, dan `/admin/shipments`.
- Satu konfirmasi tertulis `HAPUS SEMUA` sebelum eksekusi.
- Endpoint DELETE dengan CSRF, permission check, dan pesan hasil yang sama seperti aksi hapus existing.

## Non-goals

- Checkbox seleksi baris atau filter scope. Tombol menghapus seluruh isi tabel, bukan hanya hasil filter.
- Migrasi, `SoftDeletes`, arsip, atau pemulihan data.
- Perubahan pada aksi hapus per baris yang sudah ada.

## Anti-goals

- Tombol aktif tanpa konfirmasi tertulis.
- Hapus data tanpa pengecekan permission.

## Constraints

- `Order`, `Courier`, dan `Shipment` tidak memakai `SoftDeletes`.
- Hapus Order meng-cascade `courier_earnings`. Hapus Shipment meng-cascade `shipment_logs` dan `payments` dengan `shipment_id`. Hapus Courier menghilangkan wallet dan riwayat terkait. Risiko ini diterima pengguna.
- Permission yang dipakai: `orders.delete`, `shipments.delete`, `couriers.edit`. Tidak ada permission baru.
- Route `/delete-all` harus dideklarasikan sebelum route `{id}` agar tidak tertangkap sebagai parameter.

## Approaches

1. **Hard delete, tombol langsung (chosen)** — tiga endpoint DELETE dan tiga tombol. Sesuai permintaan: satu tombol, tanpa checkbox. Risiko: permanen, dicegah dengan konfirmasi ketik dan permission.
2. **Soft delete / arsip** — perlu migrasi `deleted_at` pada tiga tabel dan perubahan query di seluruh aplikasi. Lebih aman, tapi menambah kerja dan mengubah perilaku list. Ditolak karena pengguna meminta hapus permanen.
3. **Kurir dinonaktifkan saja** — menghindari hilangnya data keuangan kurir, tetapi bukan hapus. Ditolak karena pengguna memilih hard delete untuk ketiga halaman.

## Decisions (my calls)

- Satu komponen konfirmasi Blade/JS dipakai ulang di tiga halaman, mengikuti pola modal yang sudah ada di `resources/views/admin/`.
- Text tombol dan konfirmasi: `Hapus Semua` dan `HAPUS SEMUA`.
- Modal menampilkan jumlah baris yang akan dihapus, lalu input wajib diketik persis `HAPUS SEMUA`.
- Saat request berjalan, tombol submit modal berstatus sibuk dengan teks `Menghapus…` dan tidak bisa diklik dua kali.
- Shipment memakai endpoint existing `admin.shipments.destroy-all` → `ShipmentController@destroyAll`; hanya UI yang ditambah.
- Order memakai `AdminController@destroyAllOrders`; Kurir memakai `AdminController@destroyAllCouriers`.
- Mapping permission baru: `admin.orders.destroy-all => orders.delete`, `admin.couriers.destroy-all => couriers.edit`. `admin.shipments.destroy-all` sudah ada.

## Left to builder

- Implementasi route, controller, view, dan komponen konfirmasi mengikuti pola file yang sudah ada.
- Feature test untuk tiap endpoint: permission ditolak, semua baris terhapus, pesan sukses.
- Feature test untuk tombol: tampil bila permission ada, tidak tampil bila tidak ada.
