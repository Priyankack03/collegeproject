import 'dart:async';
import 'dart:io' show SocketException;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../services/api_client.dart';
import '../services/auth_provider.dart';
import '../theme/gmu_theme.dart';

class LoginScreen extends StatefulWidget {
  final VoidCallback onGoInitialSetup;

  const LoginScreen({super.key, required this.onGoInitialSetup});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  String _roleTab = 'ADMIN'; // ADMIN, DRIVER, PETROL_BUNK
  final _identifierCtrl = TextEditingController();
  final _passwordCtrl = TextEditingController();
  final _serverCtrl = TextEditingController();

  bool _loading = false;
  bool _needsSetup = false;
  bool _showServerConfig = false;
  String? _serverTestStatus; // testing, success, failed
  String _serverDiagnostic = '';
  String _error = '';

  @override
  void initState() {
    super.initState();
    _serverCtrl.text = ApiClient.getServerUrl().isNotEmpty
        ? ApiClient.getServerUrl()
        : ApiClient.defaultHotspotUrl;
    _checkSetup();
  }

  Future<void> _checkSetup() async {
    try {
      final res = await ApiClient.get('/auth/setup-status');
      if (mounted && res['needs_initial_setup'] == true) {
        setState(() => _needsSetup = true);
      }
    } catch (_) {}
  }

  void _selectRoleTab(String role) {
    setState(() {
      _roleTab = role;
      _error = '';
      if (role == 'ADMIN') {
        _identifierCtrl.text = 'admin';
        _passwordCtrl.text = 'admin123';
      } else if (role == 'DRIVER') {
        _identifierCtrl.text = 'driver_rajesh';
        _passwordCtrl.text = 'Driver@2026';
      } else if (role == 'PETROL_BUNK') {
        _identifierCtrl.text = 'bunk_ioc_test';
        _passwordCtrl.text = 'Bunk@2026';
      } else {
        _identifierCtrl.text = 'student_demo';
        _passwordCtrl.text = 'Student@2026';
      }
    });
  }

  Future<void> _testServer() async {
    setState(() {
      _serverTestStatus = 'testing';
      _serverDiagnostic = '';
    });
    final res = await ApiClient.testHealthDetailed(_serverCtrl.text);
    if (!mounted) return;
    if (res.ok) {
      final normalized = ApiClient.normalizeServerUrl(_serverCtrl.text);
      await ApiClient.setServerUrl(normalized);
      if (!mounted) return;
      _serverCtrl.text = normalized;
      setState(() {
        _serverTestStatus = 'success';
        _serverDiagnostic = res.message;
        _error = '';
      });
      _checkSetup();
    } else {
      setState(() {
        _serverTestStatus = 'failed';
        _serverDiagnostic = res.message;
      });
    }
  }

  Future<void> _submit() async {
    final id = _identifierCtrl.text.trim();
    final pw = _passwordCtrl.text;
    if (id.isEmpty || pw.isEmpty) {
      setState(() => _error = 'Email/username and password are required.');
      return;
    }

    final auth = context.read<AuthProvider>();
    final enteredServer = ApiClient.normalizeServerUrl(_serverCtrl.text);
    if (enteredServer.isNotEmpty && enteredServer != ApiClient.getServerUrl()) {
      await ApiClient.setServerUrl(enteredServer);
      if (!mounted) return;
      _serverCtrl.text = enteredServer;
    }

    setState(() {
      _loading = true;
      _error = '';
    });

    try {
      if (_roleTab == 'STUDENT') {
        await auth.studentLogin(id, pw);
      } else {
        await auth.login(id, pw);
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } on TimeoutException {
      final target = ApiClient.getBaseApiUrl();
      if (mounted) {
        setState(() {
          _error = 'Timed out reaching backend ($target). Check hotspot Wi-Fi and Windows Firewall port 5000.';
          _serverDiagnostic = 'Timed out connecting to $target/health';
          _showServerConfig = true;
        });
      }
    } on SocketException catch (e) {
      final target = ApiClient.getBaseApiUrl();
      if (mounted) {
        setState(() {
          _error = 'Cannot reach backend at $target (${e.message}). Check Server IP settings below.';
          _serverDiagnostic = 'Connection error at $target/health: ${e.message}';
          _showServerConfig = true;
        });
      }
    } catch (e) {
      final target = ApiClient.getBaseApiUrl();
      if (mounted) {
        setState(() {
          _error = 'Cannot reach backend server ($target). Check Server IP settings below.';
          _serverDiagnostic = e.toString();
          _showServerConfig = true;
        });
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  void dispose() {
    _identifierCtrl.dispose();
    _passwordCtrl.dispose();
    _serverCtrl.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final isWide = MediaQuery.of(context).size.width >= 640;

    return Scaffold(
      body: Container(
        width: double.infinity,
        height: double.infinity,
        decoration: const BoxDecoration(
          gradient: LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [
              GmuColors.maroonGradientTop,
              GmuColors.maroonGradientMid,
              GmuColors.maroonGradientBottom,
            ],
          ),
        ),
        child: SafeArea(
          child: Column(
            children: [
              Expanded(
                child: Center(
                  child: SingleChildScrollView(
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 24),
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 448),
                      child: Column(
                        children: [
                          Image.asset('assets/images/gmu_emblem.png', height: isWide ? 96 : 80),
                          const SizedBox(height: 10),
                          Text(
                            'GM UNIVERSITY',
                            style: TextStyle(
                              fontSize: isWide ? 28 : 24,
                              fontWeight: FontWeight.w800,
                              color: GmuColors.gold,
                              fontFamily: 'serif',
                              letterSpacing: 1.5,
                            ),
                          ),
                          const Text(
                            'Innovating Minds',
                            style: TextStyle(
                              fontSize: 12,
                              fontStyle: FontStyle.italic,
                              fontFamily: 'serif',
                              color: Color(0xD9F6D782),
                              letterSpacing: 0.8,
                            ),
                          ),
                          const SizedBox(height: 4),
                          const Text(
                            'BUS FUEL MANAGEMENT SYSTEM',
                            style: TextStyle(
                              fontSize: 11,
                              fontWeight: FontWeight.w700,
                              color: Color(0xE6FECDD3),
                              letterSpacing: 1.6,
                            ),
                          ),
                          const SizedBox(height: 20),

                          if (_needsSetup)
                            Container(
                              margin: const EdgeInsets.only(bottom: 16),
                              padding: const EdgeInsets.all(16),
                              decoration: BoxDecoration(
                                color: GmuColors.maroon,
                                borderRadius: BorderRadius.circular(14),
                                border: Border.all(color: GmuColors.goldMuted, width: 2),
                              ),
                              child: Row(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  const Icon(Icons.verified_user, color: GmuColors.gold, size: 22),
                                  const SizedBox(width: 12),
                                  Expanded(
                                    child: Column(
                                      crossAxisAlignment: CrossAxisAlignment.start,
                                      children: [
                                        const Text(
                                          'First-Time System Deployment',
                                          style: TextStyle(fontWeight: FontWeight.bold, color: GmuColors.gold, fontSize: 13),
                                        ),
                                        const SizedBox(height: 4),
                                        const Text(
                                          'No Administrator account has been configured yet.',
                                          style: TextStyle(color: Color(0xFFFECDD3), fontSize: 12),
                                        ),
                                        const SizedBox(height: 10),
                                        ElevatedButton(
                                          onPressed: widget.onGoInitialSetup,
                                          style: ElevatedButton.styleFrom(
                                            backgroundColor: GmuColors.goldMuted,
                                            foregroundColor: GmuColors.maroonDeep,
                                            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                                          ),
                                          child: const Text('Configure Primary Administrator →', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12)),
                                        ),
                                      ],
                                    ),
                                  ),
                                ],
                              ),
                            ),

                          // Main Login Card
                          Container(
                            decoration: BoxDecoration(
                              color: Colors.white,
                              borderRadius: BorderRadius.circular(18),
                              border: Border.all(color: GmuColors.goldMuted.withValues(alpha: 0.3)),
                              boxShadow: [
                                BoxShadow(
                                  color: Colors.black.withValues(alpha: 0.35),
                                  blurRadius: 24,
                                  offset: const Offset(0, 12),
                                ),
                              ],
                            ),
                            clipBehavior: Clip.antiAlias,
                            child: Column(
                              children: [
                                  // Role Switcher Tabs
                                  Container(
                                    color: GmuColors.slate100,
                                    padding: const EdgeInsets.all(6),
                                    child: Row(
                                      children: [
                                        _roleTabBtn('ADMIN', isWide ? 'Admin' : 'Admin', Icons.shield_outlined),
                                        const SizedBox(width: 4),
                                        _roleTabBtn('DRIVER', 'Driver', Icons.directions_bus_outlined),
                                        const SizedBox(width: 4),
                                        _roleTabBtn('PETROL_BUNK', 'Bunk', Icons.local_gas_station_outlined),
                                        const SizedBox(width: 4),
                                        _roleTabBtn('STUDENT', 'Student', Icons.school_outlined),
                                      ],
                                    ),
                                  ),
                                const Divider(height: 1, color: GmuColors.slate200),

                                Padding(
                                  padding: EdgeInsets.symmetric(horizontal: isWide ? 28 : 18, vertical: 22),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.stretch,
                                    children: [
                                      if (_error.isNotEmpty)
                                        Container(
                                          margin: const EdgeInsets.only(bottom: 14),
                                          padding: const EdgeInsets.all(10),
                                          decoration: BoxDecoration(
                                            color: GmuColors.rose50,
                                            borderRadius: BorderRadius.circular(10),
                                            border: Border.all(color: GmuColors.rose200),
                                          ),
                                          child: Row(
                                            children: [
                                              const Icon(Icons.error_outline, color: GmuColors.rose600, size: 17),
                                              const SizedBox(width: 8),
                                              Expanded(
                                                child: Text(
                                                  _error,
                                                  style: const TextStyle(fontSize: 12, color: GmuColors.rose800, fontWeight: FontWeight.w500),
                                                ),
                                              ),
                                            ],
                                          ),
                                        ),

                                      Text(
                                        _roleTab == 'DRIVER'
                                            ? 'DRIVER ID OR USERNAME'
                                            : _roleTab == 'PETROL_BUNK'
                                                ? 'PETROL BUNK STATION USERNAME'
                                                : _roleTab == 'STUDENT'
                                                    ? 'STUDENT USERNAME OR EMAIL'
                                                    : 'USERNAME OR OFFICIAL EMAIL',
                                        style: const TextStyle(
                                          fontSize: 11,
                                          fontWeight: FontWeight.w800,
                                          color: GmuColors.maroon,
                                          letterSpacing: 0.7,
                                        ),
                                      ),
                                      const SizedBox(height: 6),
                                      TextField(
                                        controller: _identifierCtrl,
                                        onSubmitted: (_) => _submit(),
                                        decoration: InputDecoration(
                                          prefixIcon: const Icon(Icons.person_outline, size: 18, color: GmuColors.slate400),
                                          hintText: _roleTab == 'DRIVER'
                                              ? 'e.g. driver_rajesh, driver1'
                                              : _roleTab == 'PETROL_BUNK'
                                                  ? 'e.g. bunk_ioc_test'
                                                  : _roleTab == 'STUDENT'
                                                      ? 'e.g. student_demo or student@gmu.ac.in'
                                                      : 'admin or admin@college.edu',
                                        ),
                                      ),
                                      const SizedBox(height: 14),

                                      const Text(
                                        'PASSWORD',
                                        style: TextStyle(
                                          fontSize: 11,
                                          fontWeight: FontWeight.w800,
                                          color: GmuColors.maroon,
                                          letterSpacing: 0.7,
                                        ),
                                      ),
                                      const SizedBox(height: 6),
                                      TextField(
                                        controller: _passwordCtrl,
                                        obscureText: true,
                                        onSubmitted: (_) => _submit(),
                                        decoration: const InputDecoration(
                                          prefixIcon: Icon(Icons.lock_outline, size: 18, color: GmuColors.slate400),
                                          hintText: '••••••••',
                                        ),
                                      ),
                                      const SizedBox(height: 12),

                                      // Quick Auto-Fill & Server IP
                                      Row(
                                        children: [
                                          _autofillChip(),
                                          const Spacer(),
                                          TextButton.icon(
                                            onPressed: () => setState(() => _showServerConfig = !_showServerConfig),
                                            icon: const Icon(Icons.dns_outlined, size: 14, color: GmuColors.slate500),
                                            label: const Text('Server IP', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w600, color: GmuColors.slate600)),
                                          ),
                                        ],
                                      ),
                                      const SizedBox(height: 12),

                                      SizedBox(
                                        height: 46,
                                        child: ElevatedButton(
                                          onPressed: _loading ? null : _submit,
                                          style: ElevatedButton.styleFrom(
                                            backgroundColor: GmuColors.maroon,
                                            foregroundColor: Colors.white,
                                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                          ),
                                          child: _loading
                                              ? const Row(
                                                  mainAxisAlignment: MainAxisAlignment.center,
                                                  children: [
                                                    SizedBox(
                                                      width: 16,
                                                      height: 16,
                                                      child: CircularProgressIndicator(strokeWidth: 2, color: GmuColors.goldMuted),
                                                    ),
                                                    SizedBox(width: 10),
                                                    Text('Authenticating...', style: TextStyle(fontWeight: FontWeight.bold)),
                                                  ],
                                                )
                                              : Text(
                                                  _roleTab == 'DRIVER'
                                                      ? 'Sign In to Driver Portal'
                                                      : _roleTab == 'PETROL_BUNK'
                                                          ? 'Sign In to Bunk Portal'
                                                          : _roleTab == 'STUDENT'
                                                              ? 'Sign In to Student Portal'
                                                              : 'Sign In to Admin Dashboard',
                                                  style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                                                ),
                                        ),
                                      ),

                                      if (_showServerConfig) ...[
                                        const SizedBox(height: 14),
                                        Container(
                                          padding: const EdgeInsets.all(12),
                                          decoration: BoxDecoration(
                                            color: GmuColors.slate50,
                                            borderRadius: BorderRadius.circular(12),
                                            border: Border.all(color: GmuColors.slate200),
                                          ),
                                          child: Column(
                                            crossAxisAlignment: CrossAxisAlignment.stretch,
                                            children: [
                                              Row(
                                                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                                children: [
                                                  const Text('API Host Address', style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: GmuColors.slate700)),
                                                  if (_serverTestStatus == 'success')
                                                    const Text('Connected', style: TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: GmuColors.emerald700))
                                                  else if (_serverTestStatus == 'failed')
                                                    const Text('Offline / Unreachable', style: TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: GmuColors.rose700)),
                                                ],
                                              ),
                                              const SizedBox(height: 8),
                                              TextField(
                                                controller: _serverCtrl,
                                                style: const TextStyle(fontSize: 12, fontFamily: 'monospace'),
                                                decoration: InputDecoration(
                                                  hintText: ApiClient.defaultHotspotUrl,
                                                  helperText: 'Emulator: http://10.0.2.2:5000 • Phone: http://<laptop-ip>:5000',
                                                  helperStyle: const TextStyle(fontSize: 10, color: GmuColors.slate500),
                                                ),
                                              ),
                                              if (_serverDiagnostic.isNotEmpty) ...[
                                                const SizedBox(height: 6),
                                                Text(
                                                  _serverDiagnostic,
                                                  style: TextStyle(
                                                    fontSize: 10.5,
                                                    color: _serverTestStatus == 'success' ? GmuColors.emerald700 : GmuColors.rose700,
                                                    fontWeight: FontWeight.w600,
                                                  ),
                                                ),
                                              ],
                                              const SizedBox(height: 8),
                                              Row(
                                                children: [
                                                  Expanded(
                                                    child: ElevatedButton(
                                                      onPressed: _serverTestStatus == 'testing' ? null : _testServer,
                                                      style: ElevatedButton.styleFrom(
                                                        backgroundColor: GmuColors.maroon,
                                                        foregroundColor: Colors.white,
                                                      ),
                                                      child: Text(_serverTestStatus == 'testing' ? 'Testing...' : 'Test Server', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                                                    ),
                                                  ),
                                                  const SizedBox(width: 8),
                                                  OutlinedButton(
                                                    onPressed: () async {
                                                      await ApiClient.setServerUrl('');
                                                      _serverCtrl.text = ApiClient.getServerUrl();
                                                      setState(() {
                                                        _serverTestStatus = null;
                                                        _serverDiagnostic = '';
                                                      });
                                                    },
                                                    child: const Text('Reset', style: TextStyle(fontSize: 12)),
                                                  ),
                                                ],
                                              ),
                                            ],
                                          ),
                                        ),
                                      ],
                                    ],
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
              const Padding(
                padding: EdgeInsets.only(bottom: 12),
                child: Text(
                  'GM University • Fleet Operations © 2026. All rights reserved.',
                  style: TextStyle(fontSize: 11, color: Color(0x99FECDD3)),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _roleTabBtn(String role, String label, IconData icon) {
    final active = _roleTab == role;
    return Expanded(
      child: InkWell(
        onTap: () => _selectRoleTab(role),
        borderRadius: BorderRadius.circular(10),
        child: Container(
          padding: const EdgeInsets.symmetric(vertical: 9, horizontal: 6),
          decoration: BoxDecoration(
            color: active ? GmuColors.maroon : Colors.transparent,
            borderRadius: BorderRadius.circular(10),
          ),
          child: Row(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(icon, size: 15, color: active ? GmuColors.gold : GmuColors.slate600),
              const SizedBox(width: 5),
              Flexible(
                child: Text(
                  label,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    fontSize: 11.5,
                    fontWeight: FontWeight.w700,
                    color: active ? GmuColors.gold : GmuColors.slate600,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _autofillChip() {
    String label = 'Autofill Admin';
    String targetId = 'admin';
    if (_roleTab == 'DRIVER') {
      label = 'Autofill Driver';
      targetId = 'driver_rajesh';
    } else if (_roleTab == 'PETROL_BUNK') {
      label = 'Autofill Bunk';
      targetId = 'bunk_ioc_test';
    } else if (_roleTab == 'STUDENT') {
      label = 'Autofill Student';
      targetId = 'student_demo';
    }
    final active = _identifierCtrl.text.trim() == targetId;

    return InkWell(
      onTap: () => _selectRoleTab(_roleTab),
      borderRadius: BorderRadius.circular(8),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
        decoration: BoxDecoration(
          color: active ? GmuColors.maroon : GmuColors.slate100,
          borderRadius: BorderRadius.circular(8),
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.bolt, size: 13, color: GmuColors.goldMuted),
            const SizedBox(width: 4),
            Text(
              label,
              style: TextStyle(
                fontSize: 11,
                fontWeight: FontWeight.w700,
                color: active ? GmuColors.gold : GmuColors.maroon,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
