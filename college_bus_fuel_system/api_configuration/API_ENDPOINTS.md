# PHP REST API Endpoints Reference

All API endpoints are routed through `php_backend/public/index.php`.
- **Direct API Root:** `http://127.0.0.1:5000` (Emulator: `http://10.0.2.2:5000`, LAN Phone: `http://172.21.89.52:5000`)
- **Web Proxy Root:** `http://localhost:3000` (`web_router.php` forwards `/api/*` to `127.0.0.1:5000`)
- **CORS:** `Access-Control-Allow-Origin: *`, `GET, POST, PUT, DELETE, OPTIONS` (`OPTIONS` returns `204`)
- **Authentication:** `Authorization: Bearer <access_token>` (file/PDF downloads also accept `?token=<access_token>`)

---

## 1. System Health (`php_backend/public/index.php`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/health` | Public | — | `200`: `{ status, service, engine, needs_initial_setup }` |

---

## 2. Authentication (`AuthRoutes.php` — `/api/auth`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/auth/setup-status` | Public | — | `200`: `{ needs_initial_setup, admin_count }` |
| `POST` | `/api/auth/setup-initial-admin` | Public *(only when 0 admins exist)* | `{ username, email, password, full_name, phone_number? }` | `201`: `{ message, user, access_token }` |
| `POST` | `/api/auth/login` | Public (`ADMIN`, `DRIVER`, `PETROL_BUNK`) | `{ identifier, password }` | `200`: `{ message, access_token, user, policies }` |
| `GET` | `/api/auth/me` | Authenticated | — | `200`: `{ user, policies }` |
| `POST` | `/api/auth/change-password` | Authenticated (`ADMIN`, `DRIVER`, `PETROL_BUNK`) | `{ current_password, new_password }` | `200`: `{ message }` |

---

## 3. Fuel Tickets & QR Lifecycle (`TicketRoutes.php` — `/api/tickets`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/api/tickets` | `DRIVER` | `{ bus_id?, fuel_type?, requested_litres, reason?, odometer_reading? }` | `201`: `{ message, ticket }` (`409` if active ticket/QR exists) |
| `GET` | `/api/tickets/driver-status` | `DRIVER` | — | `200`: `{ can_submit_bill, can_raise_ticket, has_active_qr, active_ticket, approved_tickets, pending_tickets, latest_rejected }` |
| `GET` | `/api/tickets` | `ADMIN`, `DRIVER` | Query: `driver_id`, `bus_id`, `status` | `200`: `{ tickets }` |
| `GET` | `/api/tickets/{id}` | `ADMIN`, `DRIVER` | — | `200`: `{ ticket }` |
| `POST` | `/api/tickets/{id}/approve` | `ADMIN` | — | `200`: `{ message, ticket }` (generates `qr_token`, 48h expiry) |
| `POST` | `/api/tickets/{id}/reject` | `ADMIN` | `{ rejection_reason }` | `200`: `{ message, ticket }` |

---

## 4. Petrol Bunk Portal (`BunkRoutes.php` — `/api/bunk`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/bunk/verify-ticket/{token}` | `PETROL_BUNK`, `ADMIN` | — | `200`: `{ valid, already_scanned, scanned_bill, ticket }` (`409` dispensed, `410` expired) |
| `POST` | `/api/bunk/confirm-dispense` | `PETROL_BUNK`, `ADMIN` | `{ qr_token, dispensed_litres?, rate_per_litre?, fuel_amount?, odometer_reading? }` | `200`: `{ message, bill_number, ticket_number, dispensed_litres, fuel_amount, ... }` |
| `GET` | `/api/bunk/scanned-bills` | `PETROL_BUNK`, `ADMIN` | — | `200`: `{ scanned_bills, count }` |
| `GET` | `/api/bunk/analytics` | `PETROL_BUNK`, `ADMIN` | Query: `period=weekly|monthly|yearly`, `offset` | `200`: `{ period, range_label, summary, fuel_type_stats, time_series, records }` |
| `GET` | `/api/bunk/reports/pdf` | `PETROL_BUNK`, `ADMIN` | Query: `period`, `offset` | `200`: `application/pdf` download |
| `GET` | `/api/bunk/history` | `PETROL_BUNK`, `ADMIN` | — | `200`: `{ history, count }` |

---

## 5. Fuel Records, Bills & Approvals (`FuelRoutes.php`, `BillRoutes.php`, `ApprovalRoutes.php`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/api/fuel/scan-receipt` | `DRIVER`, `ADMIN` | Multipart field `bill_image` (`png`, `jpg`, `jpeg`, `webp`, `pdf`) | `200`: `{ message, bill_image_filename }` |
| `POST` | `/api/fuel/submit` | `DRIVER` | `{ ticket_id, bus_id?, fuel_litres, rate_per_litre, total_cost?, odometer_reading, fuel_station_name?, fuel_type?, bill_date?, bill_image_filename }` | `201`: `{ message, fuel_record }` |
| `GET` | `/api/fuel/records` | `ADMIN`, `DRIVER` | Query: `driver_id`, `bus_id`, `status`, `fuel_type` | `200`: `{ records }` |
| `GET` | `/api/fuel/records/{id}` | `ADMIN`, `DRIVER` | — | `200`: `{ fuel_record }` |
| `PUT` | `/api/fuel/records/{id}/correct` | `DRIVER` | `{ fuel_litres?, rate_per_litre?, total_cost?, odometer_reading?, ... }` | `200`: `{ message, fuel_record }` |
| `GET` | `/api/bills/{filename}` | `ADMIN`, `DRIVER` | Bearer header or `?token=` | `200`: stored receipt file bytes |
| `POST` | `/api/approvals/{id}/approve` | `ADMIN` | `{ remarks? }` | `200`: `{ message, fuel_record }` |
| `POST` | `/api/approvals/{id}/reject` | `ADMIN` | `{ rejection_reason }` | `200`: `{ message, fuel_record }` |
| `POST` | `/api/approvals/{id}/request-correction` | `ADMIN` | `{ correction_notes }` | `200`: `{ message, fuel_record }` |

---

## 6. Fleet & Bus Routes (`BusRoutes.php` — `/api/buses`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/buses/routes` | `ADMIN`, `DRIVER`, `PETROL_BUNK` | — | `200`: `{ routes }` (12 canonical routes + stops) |
| `GET` | `/api/buses` | `ADMIN`, `DRIVER`, `PETROL_BUNK` | — | `200`: `{ buses }` |
| `GET` | `/api/buses/my-assigned` | `DRIVER` | — | `200`: `{ bus, assigned_route, route_deactivated }` |
| `GET` | `/api/buses/my-route` | `DRIVER` | — | `200`: `{ bus, assigned_route, route_deactivated }` |
| `GET` | `/api/buses/{id}` | `ADMIN`, `DRIVER`, `PETROL_BUNK` | — | `200`: `{ bus }` |
| `POST` | `/api/buses` | `ADMIN` | `{ bus_number, registration_number, model_name?, fuel_tank_capacity?, fuel_type?, current_odometer?, status?, assigned_driver_id?, bus_route? }` | `201`: `{ message, bus }` |
| `PUT` | `/api/buses/{id}` | `ADMIN` | Partial bus update fields | `200`: `{ message, bus }` |
| `DELETE` | `/api/buses/{id}` | `ADMIN` | — | `200`: `{ message }` (`409` if referenced by tickets/records) |

---

## 7. Drivers & User Accounts (`DriverRoutes.php`, `UserRoutes.php`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/drivers` | `ADMIN` | — | `200`: `{ drivers }` |
| `GET` | `/api/drivers/{id}/records` | `ADMIN`, `DRIVER` | Query: `status`, `bus_id` | `200`: `{ driver, records }` |
| `GET` | `/api/users` | `ADMIN` | Query: `role`, `is_active` | `200`: `{ users }` |
| `POST` | `/api/users` | `ADMIN` | `{ username, email, full_name, phone_number?, role, password }` | `201`: `{ message, user }` |
| `PUT` | `/api/users/{id}` | `ADMIN` | `{ full_name?, email?, phone_number?, role? }` | `200`: `{ message, user }` |
| `DELETE` | `/api/users/{id}` | `ADMIN` | — | `200`: `{ message }` (`409` if referenced by tickets/bills/records) |
| `PUT` | `/api/users/{id}/status` | `ADMIN` | `{ is_active? }` | `200`: `{ message, user }` |
| `PUT` | `/api/users/{id}/reset-password` | `ADMIN` | `{ new_password }` | `200`: `{ message }` |

---

## 8. Analytics, PDF Reports & Audit Logs (`AnalyticsRoutes.php`, `ReportRoutes.php`, `AuditRoutes.php`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/analytics/overview` | `ADMIN` | — | `200`: fleet totals, status distribution, bus efficiency, recent submissions |
| `GET` | `/api/analytics/monthly-trends` | `ADMIN` | — | `200`: `{ monthly_trends }` |
| `GET` | `/api/analytics/bus-efficiency` | `ADMIN` | — | `200`: `{ bus_efficiency }` |
| `GET` | `/api/analytics/periodic-report` | `ADMIN` | Query: `period=weekly|monthly|yearly|custom`, `offset`, `start_date`, `end_date` | `200`: `{ period, offset, range_label, start_date, end_date, summary, time_series, bus_wise }` |
| `GET` | `/api/reports/fuel-pdf` | `ADMIN` | Query: `period`, `offset`, `start_date`, `end_date` (Bearer or `?token=`) | `200`: `application/pdf` attachment |
| `GET` | `/api/audit-logs` | `ADMIN` | Query: `action`, `entity_type` | `200`: `{ audit_logs }` |

---

## 9. Bus Schedules & Student Portal (`ScheduleRoutes.php`, `StudentRoutes.php`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/schedules` | `ADMIN` | — | `200`: `{ routes, buses, schedules }` |
| `POST` | `/api/schedules` | `ADMIN` | `{ bus_id, route_id, shift_period, shift_number, is_active?, stop_times }` | `201`: `{ message, schedule_id }` |
| `PUT` | `/api/schedules/{id}` | `ADMIN` | `{ bus_id?, route_id?, shift_period?, shift_number?, is_active?, stop_times? }` | `200`: `{ message }` |
| `DELETE` | `/api/schedules/{id}` | `ADMIN` | — | `200`: `{ message }` |
| `POST` | `/api/student/login` | Public (`STUDENT` only) | `{ identifier, password }` | `200`: `{ message, access_token, user, selected_stop_name, today, policies }` |
| `GET` | `/api/student/me` | `STUDENT` | — | `200`: `{ user, selected_stop_name, today }` |
| `GET` | `/api/student/stops` | `STUDENT` | — | `200`: `{ selected_stop_name, stops }` |
| `PUT` | `/api/student/pickup-stop` | `STUDENT` | `{ stop_name }` | `200`: `{ message, selected_stop_name }` |
| `GET` | `/api/student/schedules` | `STUDENT` | Query: `shift_period=MORNING|EVENING`, `shift_number`, `stop_name` | `200`: `{ selected_stop_name, shift_period, shift_number, today, buses }` |
| `GET` | `/api/student/schedules/bus/{busId}` | `STUDENT` | — | `200`: `{ schedule, selected_stop_name, today, stops }` |
| `GET` | `/api/student/schedules/{id}` | `STUDENT` | — | `200`: `{ schedule, selected_stop_name, today, stops }` |

---

## 10. Live GPS Bus Tracking (`TrackingRoutes.php` — `/api/tracking`)

| Method | Endpoint | Roles Allowed | Request / Query | Response Summary |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/tracking/driver/status` | `DRIVER` | — | `200`: `{ bus, active_trip, latest_trip }` |
| `POST` | `/api/tracking/driver/start-trip` | `DRIVER` | `{ bus_id?, schedule_id? }` | `201`: `{ message, trip }` (starts or resumes `ACTIVE` trip on assigned bus) |
| `POST` | `/api/tracking/driver/location` | `DRIVER` | `{ trip_id, bus_id, latitude, longitude, accuracy?, speed?, heading?, timestamp? }` | `200`: `{ message, trip }` (`409` if trip ended) |
| `POST` | `/api/tracking/driver/end-trip` | `DRIVER` | `{ trip_id? }` | `200`: `{ message, trip }` (sets `ENDED` & stops sharing) |
| `GET` | `/api/tracking/student/buses` | `STUDENT` | — | `200`: `{ selected_stop_name, stale_threshold_seconds, buses }` (authorized pickup-stop buses only; status: `LIVE` / `OFFLINE` / `TRIP_ENDED` / `LOCATION_UNAVAILABLE`) |
| `GET` | `/api/tracking/student/bus/{busId}` | `STUDENT` | — | `200`: `{ bus, selected_stop_name, tracking_status, trip, stops }` (`403` if bus does not serve student's pickup stop) |
