import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import 'package:provider/provider.dart';
import '../services/api_client.dart';
import '../services/auth_provider.dart';
import '../services/qr_scanner_bridge.dart';
import '../theme/gmu_theme.dart';
import '../widgets/full_width_table.dart';
import '../widgets/page_header.dart';

class BunkDashboardScreen extends StatefulWidget {
  final VoidCallback? onOpenScannedBills;

  const BunkDashboardScreen({super.key, this.onOpenScannedBills});

  @override
  State<BunkDashboardScreen> createState() => _BunkDashboardScreenState();
}

class _BunkDashboardScreenState extends State<BunkDashboardScreen> {
  MobileScannerController? _scannerCtrl;

  bool _verifying = false;
  bool _confirming = false;
  bool _cameraActive = false;
  bool _scanningFile = false;
  bool _loadingHistory = false;
  bool _scanHandled = false;
  bool _torchOn = false;

  String? _activeQrToken;
  Map<String, dynamic>? _ticketData;
  Map<String, dynamic>? _confirmedReceipt;
  List<Map<String, dynamic>> _history = [];

  String _errorMsg = '';
  String _successMsg = '';

  @override
  void initState() {
    super.initState();
    _fetchHistory();
  }

  @override
  void dispose() {
    _scannerCtrl?.dispose();
    super.dispose();
  }

  Future<void> _fetchHistory() async {
    setState(() => _loadingHistory = true);
    try {
      final res = await ApiClient.get('/bunk/history');
      if (mounted) {
        setState(() => _history = (res['history'] as List?)?.cast<Map<String, dynamic>>() ?? []);
      }
    } catch (_) {
    } finally {
      if (mounted) setState(() => _loadingHistory = false);
    }
  }

  Future<void> _startCamera() async {
    await _stopCamera();
    try {
      final ctrl = MobileScannerController(
        detectionSpeed: DetectionSpeed.noDuplicates,
        facing: CameraFacing.back,
        formats: const [BarcodeFormat.qrCode],
        returnImage: false,
      );
      if (!mounted) {
        await ctrl.dispose();
        return;
      }
      setState(() {
        _errorMsg = '';
        _scanHandled = false;
        _torchOn = false;
        _scannerCtrl = ctrl;
        _cameraActive = true;
      });
    } catch (e) {
      if (mounted) {
        setState(() {
          _cameraActive = false;
          _scannerCtrl = null;
          _errorMsg = 'Unable to initialize camera scanner ($e). Please check camera permissions or use "Scan QR Photo".';
        });
      }
    }
  }

  Future<void> _stopCamera() async {
    final ctrl = _scannerCtrl;
    _scannerCtrl = null;
    if (ctrl != null) {
      try {
        await ctrl.stop();
      } catch (_) {}
      try {
        await ctrl.dispose();
      } catch (_) {}
    }
    if (mounted) {
      setState(() {
        _cameraActive = false;
        _torchOn = false;
        _scanHandled = false;
      });
    }
  }

  Future<void> _toggleTorch() async {
    final ctrl = _scannerCtrl;
    if (ctrl == null) return;
    try {
      await ctrl.toggleTorch();
      if (mounted) setState(() => _torchOn = !_torchOn);
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Torch / flash is not supported on this camera.')),
        );
      }
    }
  }

  Future<void> _switchCamera() async {
    final ctrl = _scannerCtrl;
    if (ctrl == null) return;
    try {
      await ctrl.switchCamera();
    } catch (_) {}
  }

  Future<void> _scanPhotoFile() async {
    final picker = ImagePicker();
    final file = await picker.pickImage(source: ImageSource.gallery);
    if (file == null) return;

    setState(() {
      _scanningFile = true;
      _errorMsg = '';
    });
    try {
      final bytes = await file.readAsBytes();
      final decoded = QrScannerBridge.decodeQrBytes(bytes).trim();
      if (decoded.isEmpty) {
        if (mounted) {
          setState(() => _errorMsg = 'Selected photo does not contain a readable QR code.');
        }
        return;
      }
      await _verifyToken(decoded);
    } catch (_) {
      if (mounted) {
        setState(() => _errorMsg = 'Could not detect a clear Fuel Ticket QR code in the selected photo. Please capture a clearer QR image or use the live camera scanner.');
      }
    } finally {
      if (mounted) setState(() => _scanningFile = false);
    }
  }

  Future<void> _verifyToken(String rawToken) async {
    final token = rawToken.trim();
    if (token.isEmpty) {
      setState(() {
        _errorMsg = 'Scanned QR code is empty or invalid.';
        _scanHandled = false;
      });
      return;
    }

    setState(() {
      _verifying = true;
      _errorMsg = '';
      _successMsg = '';
      _confirmedReceipt = null;
      _ticketData = null;
    });

    try {
      final res = await ApiClient.get('/bunk/verify-ticket/${Uri.encodeComponent(token)}');
      if (res['valid'] == true && res['ticket'] != null) {
        final t = res['ticket'] as Map<String, dynamic>;
        final scannedBill = res['scanned_bill'] as Map<String, dynamic>?;
        await _stopCamera();
        if (mounted) {
          setState(() {
            _activeQrToken = token;
            _ticketData = t;
            final billNum = scannedBill?['bill_number']?.toString() ?? '';
            _successMsg = billNum.isNotEmpty
                ? 'QR Verified & Scanned Bill ($billNum) saved to MySQL.'
                : 'QR Verified and saved to Driver Scanned Bills.';
          });
        }
      } else {
        if (mounted) {
          setState(() {
            _errorMsg = 'Invalid or unrecognized ticket QR code.';
            _scanHandled = false;
          });
        }
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(() {
          _errorMsg = e.message;
          _scanHandled = false;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _errorMsg = 'Unable to verify scanned QR code. Please check server connection.';
          _scanHandled = false;
        });
      }
    } finally {
      if (mounted) setState(() => _verifying = false);
    }
  }

  Future<void> _confirmDispense() async {
    final t = _ticketData;
    final token = _activeQrToken;
    if (t == null || token == null || token.isEmpty) return;

    final litres = double.tryParse((t['approved_litres'] ?? t['requested_litres'] ?? '0').toString()) ?? 0.0;
    if (litres <= 0) {
      setState(() => _errorMsg = 'Invalid approved fuel quantity on this ticket.');
      return;
    }

    setState(() {
      _confirming = true;
      _errorMsg = '';
    });

    try {
      final res = await ApiClient.post('/bunk/confirm-dispense', {
        'qr_token': token,
        'dispensed_litres': litres,
      });
      if (mounted) {
        setState(() {
          _confirmedReceipt = res;
          _successMsg = 'Fuel dispensing of $litres L for Ticket #${res['ticket_number']} saved to MySQL!';
          _ticketData = null;
          _activeQrToken = null;
        });
      }
      await _fetchHistory();
    } on ApiException catch (e) {
      if (mounted) setState(() => _errorMsg = e.message);
    } finally {
      if (mounted) setState(() => _confirming = false);
    }
  }

  void _resetForNext() {
    setState(() {
      _ticketData = null;
      _confirmedReceipt = null;
      _activeQrToken = null;
      _errorMsg = '';
      _successMsg = '';
      _scanHandled = false;
    });
  }

  String _cameraErrorMessage(MobileScannerException error) {
    switch (error.errorCode) {
      case MobileScannerErrorCode.permissionDenied:
        return 'Camera permission denied. Allow camera access in browser/device settings and retry, or use "Scan QR Photo".';
      case MobileScannerErrorCode.unsupported:
        return 'Live camera is unsupported or no camera device was found on this device. Use "Scan QR Photo" to scan a QR image.';
      case MobileScannerErrorCode.controllerNotAttached:
      case MobileScannerErrorCode.controllerDisposed:
      case MobileScannerErrorCode.controllerInitializing:
        return 'Initializing camera scanner... Please wait or tap Retry Camera.';
      default:
        return error.errorDetails?.message ?? 'Camera scanner unavailable (${error.errorCode.name}). Use "Scan QR Photo" instead.';
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = context.watch<AuthProvider>().user;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        PageHeader(
          title: 'QR Scanner & Fuel Dispensing',
          subtitle: 'Station: ${user?.fullName ?? user?.username ?? 'Authorized Fuel Station'} • Scan Driver QR Voucher',
          leadingIcon: Container(
            width: 38,
            height: 38,
            decoration: BoxDecoration(color: GmuColors.maroon, borderRadius: BorderRadius.circular(10)),
            child: const Icon(Icons.qr_code_scanner, color: GmuColors.goldMuted, size: 22),
          ),
        ),
        const SizedBox(height: 16),

        if (_errorMsg.isNotEmpty)
          Container(
            width: double.infinity,
            margin: const EdgeInsets.only(bottom: 16),
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: GmuColors.rose50,
              borderRadius: BorderRadius.circular(10),
              border: const Border(left: BorderSide(color: GmuColors.rose600, width: 4)),
            ),
            child: Row(
              children: [
                const Icon(Icons.error_outline, color: GmuColors.rose600),
                const SizedBox(width: 10),
                Expanded(child: Text(_errorMsg, style: const TextStyle(fontWeight: FontWeight.bold, color: GmuColors.rose700))),
              ],
            ),
          ),

        if (_successMsg.isNotEmpty)
          Container(
            width: double.infinity,
            margin: const EdgeInsets.only(bottom: 16),
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: GmuColors.emerald50,
              borderRadius: BorderRadius.circular(10),
              border: const Border(left: BorderSide(color: GmuColors.emerald600, width: 4)),
            ),
            child: Row(
              children: [
                const Icon(Icons.check_circle_outline, color: GmuColors.emerald600),
                const SizedBox(width: 10),
                Expanded(child: Text(_successMsg, style: const TextStyle(fontWeight: FontWeight.bold, color: GmuColors.emerald800))),
              ],
            ),
          ),

        if (_confirmedReceipt != null) _buildConfirmedCard(),
        if (_ticketData == null && _confirmedReceipt == null) _buildScanCard(),
        if (_ticketData != null && _confirmedReceipt == null) _buildVerifyAndDispenseCard(),

        const SizedBox(height: 22),
        _buildHistoryTable(),
      ],
    );
  }

  Widget _buildConfirmedCard() {
    final c = _confirmedReceipt!;
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(24),
      decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(14), border: Border.all(color: GmuColors.emerald600, width: 2)),
      child: Column(
        children: [
          Container(
            width: 60,
            height: 60,
            decoration: const BoxDecoration(color: GmuColors.emerald50, shape: BoxShape.circle),
            child: const Icon(Icons.check, color: GmuColors.emerald600, size: 34),
          ),
          const SizedBox(height: 12),
          const Text('Fuel Dispensing Completed', style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800, fontFamily: 'serif')),
          const Text('Scanned bill permanently saved in MySQL.', style: TextStyle(fontSize: 12, color: GmuColors.slate500)),
          const SizedBox(height: 16),
          ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 460),
            child: Container(
              padding: const EdgeInsets.all(16),
              decoration: BoxDecoration(color: GmuColors.slate50, borderRadius: BorderRadius.circular(10), border: Border.all(color: GmuColors.slate200)),
              child: Column(
                children: [
                  _receiptRow('Bill Number:', c['bill_number']?.toString() ?? ''),
                  _receiptRow('Ticket Number:', c['ticket_number']?.toString() ?? ''),
                  _receiptRow('Driver:', '${c['driver_name'] ?? ''} (#${c['driver_id'] ?? ''})'),
                  _receiptRow('Bus Identifier:', c['bus_number']?.toString() ?? ''),
                  _receiptRow('Fuel Type:', c['fuel_type']?.toString() ?? 'DIESEL'),
                  _receiptRow('Fuel Supplied:', '${c['dispensed_litres']} Litres', highlight: GmuColors.emerald700),
                  _receiptRow('Dispense Time:', c['dispensed_at_ist']?.toString() ?? ''),
                  _receiptRow('Recorded Station:', c['station_name']?.toString() ?? ''),
                ],
              ),
            ),
          ),
          const SizedBox(height: 18),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            alignment: WrapAlignment.center,
            children: [
              ElevatedButton.icon(
                onPressed: _resetForNext,
                style: ElevatedButton.styleFrom(backgroundColor: GmuColors.maroon, foregroundColor: Colors.white, padding: const EdgeInsets.symmetric(horizontal: 22, vertical: 12)),
                icon: const Icon(Icons.qr_code_scanner, size: 18),
                label: const Text('Scan Next Fuel Ticket', style: TextStyle(fontWeight: FontWeight.bold)),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _receiptRow(String k, String v, {Color? highlight}) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          Text(k, style: const TextStyle(fontSize: 12, color: GmuColors.slate500)),
          Flexible(
            child: Text(
              v,
              textAlign: TextAlign.right,
              style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w700, fontFamily: 'monospace', color: highlight ?? GmuColors.slate900),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildScanCard() {
    return Container(
      decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(14), border: Border.all(color: GmuColors.slate200)),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.all(20),
            child: _cameraActive && _scannerCtrl != null
                ? Center(
                    child: Column(
                      children: [
                        ConstrainedBox(
                          constraints: const BoxConstraints(maxWidth: 460),
                          child: Container(
                            width: double.infinity,
                            height: 320,
                            decoration: BoxDecoration(
                              color: Colors.black,
                              borderRadius: BorderRadius.circular(14),
                              border: Border.all(color: GmuColors.maroon, width: 2),
                            ),
                            clipBehavior: Clip.antiAlias,
                            child: Stack(
                              fit: StackFit.expand,
                              children: [
                                MobileScanner(
                                  controller: _scannerCtrl!,
                                  errorBuilder: (context, error) {
                                    return Container(
                                      color: const Color(0xFF1E293B),
                                      padding: const EdgeInsets.all(20),
                                      child: Column(
                                        mainAxisAlignment: MainAxisAlignment.center,
                                        children: [
                                          const Icon(Icons.videocam_off_rounded, color: GmuColors.gold, size: 40),
                                          const SizedBox(height: 10),
                                          Text(
                                            _cameraErrorMessage(error),
                                            textAlign: TextAlign.center,
                                            style: const TextStyle(color: Colors.white, fontSize: 12.5, height: 1.4),
                                          ),
                                          const SizedBox(height: 14),
                                          Wrap(
                                            spacing: 8,
                                            runSpacing: 8,
                                            alignment: WrapAlignment.center,
                                            children: [
                                              ElevatedButton.icon(
                                                onPressed: _startCamera,
                                                style: ElevatedButton.styleFrom(backgroundColor: GmuColors.maroon, foregroundColor: GmuColors.gold),
                                                icon: const Icon(Icons.refresh, size: 15),
                                                label: const Text('Retry Camera', style: TextStyle(fontSize: 12)),
                                              ),
                                              OutlinedButton.icon(
                                                onPressed: _scanPhotoFile,
                                                style: OutlinedButton.styleFrom(foregroundColor: Colors.white, side: const BorderSide(color: Colors.white54)),
                                                icon: const Icon(Icons.image_outlined, size: 15),
                                                label: const Text('Scan QR Photo', style: TextStyle(fontSize: 12)),
                                              ),
                                            ],
                                          ),
                                        ],
                                      ),
                                    );
                                  },
                                  onDetect: (capture) {
                                    if (_scanHandled || _verifying) return;
                                    final raw = capture.barcodes.firstOrNull?.rawValue?.trim() ?? '';
                                    if (raw.isNotEmpty) {
                                      _scanHandled = true;
                                      _verifyToken(raw);
                                    }
                                  },
                                ),
                                Positioned(
                                  bottom: 10,
                                  left: 12,
                                  right: 12,
                                  child: Row(
                                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                    children: [
                                      Container(
                                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
                                        decoration: BoxDecoration(
                                          color: Colors.black54,
                                          borderRadius: BorderRadius.circular(999),
                                        ),
                                        child: Text(
                                          _verifying ? 'Verifying QR...' : 'Align Driver QR inside frame',
                                          style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w600),
                                        ),
                                      ),
                                      Row(
                                        children: [
                                          IconButton.filled(
                                            onPressed: _toggleTorch,
                                            style: IconButton.styleFrom(backgroundColor: Colors.black54),
                                            icon: Icon(_torchOn ? Icons.flash_on : Icons.flash_off, color: GmuColors.gold, size: 18),
                                            tooltip: 'Toggle Flash',
                                          ),
                                          const SizedBox(width: 6),
                                          IconButton.filled(
                                            onPressed: _switchCamera,
                                            style: IconButton.styleFrom(backgroundColor: Colors.black54),
                                            icon: const Icon(Icons.cameraswitch, color: Colors.white, size: 18),
                                            tooltip: 'Switch Camera',
                                          ),
                                        ],
                                      ),
                                    ],
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                        const SizedBox(height: 14),
                        ElevatedButton.icon(
                          onPressed: _verifying ? null : _stopCamera,
                          style: ElevatedButton.styleFrom(
                            backgroundColor: GmuColors.rose600,
                            foregroundColor: Colors.white,
                          ),
                          icon: const Icon(Icons.videocam_off, size: 16),
                          label: const Text('Close Camera', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                        ),
                      ],
                    ),
                  )
                : Container(
                    padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 28),
                    decoration: BoxDecoration(
                      color: GmuColors.slate50,
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: GmuColors.slate200),
                    ),
                    child: Column(
                      children: [
                        Container(
                          width: 58,
                          height: 58,
                          decoration: BoxDecoration(
                            color: GmuColors.maroon.withValues(alpha: 0.08),
                            shape: BoxShape.circle,
                          ),
                          child: const Icon(Icons.qr_code_scanner, size: 30, color: GmuColors.maroon),
                        ),
                        const SizedBox(height: 12),
                        const Text(
                          'Ready to Scan Driver QR Voucher',
                          style: TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: GmuColors.slate900),
                        ),
                        const SizedBox(height: 6),
                        const Text(
                          'Click "Open Camera Scanner" to scan the Driver\'s approved QR code directly, or use "Scan QR Photo" to upload a QR image.',
                          textAlign: TextAlign.center,
                          style: TextStyle(fontSize: 12.5, color: GmuColors.slate500),
                        ),
                        const SizedBox(height: 16),
                        Wrap(
                          spacing: 10,
                          runSpacing: 10,
                          alignment: WrapAlignment.center,
                          children: [
                            ElevatedButton.icon(
                              onPressed: _verifying ? null : _startCamera,
                              style: ElevatedButton.styleFrom(
                                backgroundColor: GmuColors.maroon,
                                foregroundColor: GmuColors.gold,
                                padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 12),
                              ),
                              icon: const Icon(Icons.camera_alt, size: 17),
                              label: const Text('Open Camera Scanner', style: TextStyle(fontWeight: FontWeight.bold)),
                            ),
                            OutlinedButton.icon(
                              onPressed: _scanningFile || _verifying ? null : _scanPhotoFile,
                              style: OutlinedButton.styleFrom(
                                padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 12),
                              ),
                              icon: const Icon(Icons.image_outlined, size: 17),
                              label: Text(_scanningFile ? 'Decoding...' : 'Scan QR Photo', style: const TextStyle(fontWeight: FontWeight.bold)),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
          ),
        ],
      ),
    );
  }

  Widget _buildVerifyAndDispenseCard() {
    final t = _ticketData!;
    return Container(
      decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(14), border: Border.all(color: GmuColors.slate300)),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 14),
            color: GmuColors.amber50,
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                const Row(
                  children: [
                    Icon(Icons.check_circle, color: GmuColors.emerald600, size: 20),
                    SizedBox(width: 8),
                    Text('APPROVED TICKET VERIFIED', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 13, color: GmuColors.amber950)),
                  ],
                ),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(6), border: Border.all(color: GmuColors.amber200)),
                  child: Text(t['ticket_number']?.toString() ?? '', style: const TextStyle(fontFamily: 'monospace', fontWeight: FontWeight.bold, fontSize: 12)),
                ),
              ],
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                LayoutBuilder(
                  builder: (context, constraints) {
                    final w = constraints.maxWidth >= 600 ? (constraints.maxWidth - 12) / 2 : constraints.maxWidth;
                    return Wrap(
                      spacing: 12,
                      runSpacing: 12,
                      children: [
                        _infoTile(w, 'BUS NUMBER & REG', '${t['bus_number']}', sub: t['bus_registration']?.toString() ?? ''),
                        _infoTile(w, 'ASSIGNED DRIVER', '${t['driver_name']} (ID #${t['driver_id']})', sub: t['driver_phone']?.toString() ?? 'Verified driver'),
                        _infoTile(w, 'APPROVED MAX FUEL', '${t['approved_litres']} Litres', sub: 'Fuel Type: ${t['fuel_type']}', highlight: GmuColors.emerald700),
                        _infoTile(w, 'QR TOKEN VALIDITY', 'Valid & Active', sub: t['qr_expires_at_ist']?.toString() ?? ''),
                      ],
                    );
                  },
                ),
                const SizedBox(height: 18),
                Row(
                  mainAxisAlignment: MainAxisAlignment.end,
                  children: [
                    TextButton(onPressed: _resetForNext, child: const Text('Cancel / Re-Scan')),
                    const SizedBox(width: 10),
                    ElevatedButton.icon(
                      onPressed: _confirming ? null : _confirmDispense,
                      style: ElevatedButton.styleFrom(backgroundColor: GmuColors.maroon, foregroundColor: Colors.white, padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 14)),
                      icon: const Icon(Icons.check_circle_outline, size: 18),
                      label: Text(_confirming ? 'Recording...' : 'Confirm Fuel Dispensed', style: const TextStyle(fontWeight: FontWeight.bold)),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _infoTile(double width, String label, String val, {String sub = '', Color? highlight}) {
    return Container(
      width: width,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: GmuColors.slate50, borderRadius: BorderRadius.circular(10), border: Border.all(color: GmuColors.slate200)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: const TextStyle(fontSize: 10, fontWeight: FontWeight.w800, color: GmuColors.slate400)),
          const SizedBox(height: 4),
          Text(val, style: TextStyle(fontSize: 14, fontWeight: FontWeight.w800, color: highlight ?? GmuColors.slate900)),
          if (sub.isNotEmpty) Text(sub, style: const TextStyle(fontSize: 11, fontFamily: 'monospace', color: GmuColors.slate500)),
        ],
      ),
    );
  }

  Widget _buildHistoryTable() {
    return Container(
      width: double.infinity,
      decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(14), border: Border.all(color: GmuColors.slate200)),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 14),
            color: GmuColors.slate50,
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                const Expanded(
                  child: Text(
                    'RECENT STATION DISPENSING HISTORY',
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontSize: 12, fontWeight: FontWeight.w800, color: GmuColors.slate700),
                  ),
                ),
                const SizedBox(width: 8),
                TextButton.icon(
                  onPressed: _loadingHistory ? null : _fetchHistory,
                  icon: const Icon(Icons.refresh, size: 15),
                  label: const Text('Refresh', style: TextStyle(fontSize: 12)),
                ),
              ],
            ),
          ),
          const Divider(height: 1, color: GmuColors.slate200),
          if (_history.isEmpty)
            const Padding(
              padding: EdgeInsets.all(28),
              child: Center(child: Text('No recent fueling records confirmed by this station account yet.', style: TextStyle(fontSize: 12, color: GmuColors.slate400))),
            )
          else
            FullWidthTable(
              child: DataTable(
                headingRowColor: WidgetStateProperty.all(GmuColors.slate100),
                columns: const [
                  DataColumn(label: Text('TICKET #', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800))),
                  DataColumn(label: Text('BUS', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800))),
                  DataColumn(label: Text('DRIVER', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800))),
                  DataColumn(label: Text('DISPENSED (L)', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800))),
                  DataColumn(label: Text('TIMESTAMP (IST)', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800))),
                ],
                rows: _history.map((h) {
                  return DataRow(
                    cells: [
                      DataCell(Text(h['ticket_number']?.toString() ?? '', style: const TextStyle(fontFamily: 'monospace', fontWeight: FontWeight.bold))),
                      DataCell(Text(h['bus_number']?.toString() ?? '')),
                      DataCell(Text(h['driver_name']?.toString() ?? '')),
                      DataCell(Text('${h['dispensed_litres']} L', style: const TextStyle(fontWeight: FontWeight.bold, color: GmuColors.emerald700))),
                      DataCell(Text(h['dispensed_at_ist']?.toString() ?? '', style: const TextStyle(fontFamily: 'monospace', fontSize: 11.5, color: GmuColors.slate500))),
                    ],
                  );
                }).toList(),
              ),
            ),
        ],
      ),
    );
  }
}
