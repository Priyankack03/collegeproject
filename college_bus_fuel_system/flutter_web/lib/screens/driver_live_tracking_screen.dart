import 'dart:async';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:geolocator/geolocator.dart';
import '../services/api_client.dart';
import '../theme/gmu_theme.dart';
import '../widgets/page_header.dart';

class DriverLiveTrackingScreen extends StatefulWidget {
  final VoidCallback onBack;

  const DriverLiveTrackingScreen({
    super.key,
    required this.onBack,
  });

  @override
  State<DriverLiveTrackingScreen> createState() => _DriverLiveTrackingScreenState();
}

class _DriverLiveTrackingScreenState extends State<DriverLiveTrackingScreen> {
  Map<String, dynamic>? _bus;
  Map<String, dynamic>? _activeTrip;
  Map<String, dynamic>? _latestTrip;

  bool _loading = true;
  bool _busyAction = false;
  bool _gpsStreamActive = false;

  LocationPermission _permission = LocationPermission.denied;
  bool _gpsServiceEnabled = true;

  Position? _latestPosition;
  DateTime? _lastSentAt;
  String _connectionStatus = 'Connected'; // Connected | Sending... | Offline (Retrying)
  String _statusBanner = '';
  String _errorMsg = '';

  StreamSubscription<Position>? _posSub;
  Timer? _uploadTimer;
  bool _sendingLocation = false;

  @override
  void initState() {
    super.initState();
    _initScreen();
  }

  @override
  void dispose() {
    _stopLocalGpsListeners();
    super.dispose();
  }

  void _stopLocalGpsListeners() {
    _posSub?.cancel();
    _posSub = null;
    _uploadTimer?.cancel();
    _uploadTimer = null;
    _gpsStreamActive = false;
  }

  Future<void> _initScreen() async {
    setState(() {
      _loading = true;
      _errorMsg = '';
    });
    await _refreshLocationPermissionState();
    await _fetchServerStatus();
    if (mounted) {
      setState(() => _loading = false);
      if (_activeTrip != null && _hasLocationPermission()) {
        await _beginGpsStreamAndUploads();
      }
    }
  }

  bool _hasLocationPermission() {
    return _permission == LocationPermission.whileInUse ||
        _permission == LocationPermission.always;
  }

  Future<void> _refreshLocationPermissionState() async {
    try {
      final enabled = await Geolocator.isLocationServiceEnabled();
      final perm = await Geolocator.checkPermission();
      if (mounted) {
        setState(() {
          _gpsServiceEnabled = enabled;
          _permission = perm;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() => _gpsServiceEnabled = false);
      }
    }
  }

  Future<bool> _ensurePermissionForTrip() async {
    await _refreshLocationPermissionState();
    if (!_gpsServiceEnabled) {
      if (mounted) {
        setState(() {
          _errorMsg = 'Phone GPS / Location Service is turned off. Please enable Location in your device settings.';
        });
      }
      return false;
    }

    if (!_hasLocationPermission()) {
      final requested = await Geolocator.requestPermission();
      if (mounted) setState(() => _permission = requested);
      if (requested != LocationPermission.whileInUse &&
          requested != LocationPermission.always) {
        if (mounted) {
          setState(() {
            _errorMsg = requested == LocationPermission.deniedForever
                ? 'Location permission is permanently denied. Enable Location for this app in Android App Settings.'
                : 'Location permission was denied. Allow GPS access to share your bus location.';
          });
        }
        return false;
      }
    }
    return true;
  }

  Future<void> _fetchServerStatus() async {
    try {
      final res = await ApiClient.get('/tracking/driver/status');
      if (!mounted) return;
      setState(() {
        _bus = res['bus'] as Map<String, dynamic>?;
        _activeTrip = res['active_trip'] as Map<String, dynamic>?;
        _latestTrip = res['latest_trip'] as Map<String, dynamic>?;
        _connectionStatus = 'Connected';
      });
    } on ApiException catch (e) {
      if (mounted) {
        setState(() {
          _errorMsg = e.message;
          _connectionStatus = 'Connected';
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _connectionStatus = 'Offline (Retrying)';
          _errorMsg = 'Cannot reach backend server to sync trip status.';
        });
      }
    }
  }

  Future<void> _startTrip() async {
    if (_busyAction) return;
    if (_bus == null) {
      setState(() => _errorMsg = 'No active bus is assigned to your account.');
      return;
    }

    setState(() {
      _busyAction = true;
      _errorMsg = '';
      _statusBanner = '';
    });

    try {
      final permitted = await _ensurePermissionForTrip();
      if (!permitted) return;

      final res = await ApiClient.post('/tracking/driver/start-trip', {
        'bus_id': _bus!['id'],
      });
      final trip = res['trip'] as Map<String, dynamic>?;
      if (!mounted) return;

      setState(() {
        _activeTrip = trip;
        _latestTrip = trip;
        _connectionStatus = 'Connected';
        _statusBanner = res['message']?.toString() ?? 'Live GPS trip started.';
      });

      await _beginGpsStreamAndUploads();
    } on ApiException catch (e) {
      if (mounted) setState(() => _errorMsg = e.message);
    } catch (_) {
      if (mounted) {
        setState(() {
          _connectionStatus = 'Offline (Retrying)';
          _errorMsg = 'Network unavailable. Could not start trip.';
        });
      }
    } finally {
      if (mounted) setState(() => _busyAction = false);
    }
  }

  Future<void> _beginGpsStreamAndUploads() async {
    _stopLocalGpsListeners();
    if (_activeTrip == null) return;

    try {
      setState(() => _gpsStreamActive = true);

      try {
        final current = await Geolocator.getCurrentPosition(
          locationSettings: const LocationSettings(
            accuracy: LocationAccuracy.high,
            timeLimit: Duration(seconds: 10),
          ),
        );
        if (!mounted || _activeTrip == null) return;
        setState(() => _latestPosition = current);
        await _pushPosition(current);
      } catch (_) {
        // Initial fix timed out cleanly; stream + timer will continue trying
      }

      _posSub = Geolocator.getPositionStream(
        locationSettings: const LocationSettings(
          accuracy: LocationAccuracy.high,
          distanceFilter: 5,
        ),
      ).listen(
        (pos) {
          if (!mounted || _activeTrip == null) return;
          setState(() => _latestPosition = pos);
        },
        onError: (_) {
          if (mounted) {
            setState(() {
              _errorMsg = 'GPS signal temporarily unavailable. Waiting for satellite/location lock...';
            });
          }
        },
      );

      _uploadTimer = Timer.periodic(const Duration(seconds: 5), (_) async {
        if (!mounted || _activeTrip == null) {
          _stopLocalGpsListeners();
          return;
        }
        Position? pos = _latestPosition;
        if (pos == null) {
          try {
            pos = await Geolocator.getLastKnownPosition();
          } catch (_) {}
        }
        if (pos != null) {
          await _pushPosition(pos);
        }
      });
    } catch (e) {
      if (mounted) {
        setState(() {
          _gpsStreamActive = false;
          _errorMsg = 'Unable to start GPS listener: $e';
        });
      }
    }
  }

  Future<void> _pushPosition(Position pos) async {
    if (_sendingLocation || _activeTrip == null || _bus == null) return;
    _sendingLocation = true;
    if (mounted) setState(() => _connectionStatus = 'Sending...');

    try {
      final tripId = _activeTrip!['trip_id'] ?? _activeTrip!['id'];
      final busId = _bus!['id'];
      final res = await ApiClient.post('/tracking/driver/location', {
        'trip_id': tripId,
        'bus_id': busId,
        'latitude': pos.latitude,
        'longitude': pos.longitude,
        'accuracy': pos.accuracy,
        'speed': pos.speed < 0 ? 0.0 : pos.speed,
        'heading': pos.heading < 0 ? 0.0 : pos.heading,
        'timestamp': pos.timestamp.toUtc().toIso8601String(),
      });
      if (!mounted) return;
      final updatedTrip = res['trip'] as Map<String, dynamic>?;
      setState(() {
        _lastSentAt = DateTime.now();
        _connectionStatus = 'Connected';
        _errorMsg = '';
        if (updatedTrip != null) {
          _activeTrip = updatedTrip;
          _latestTrip = updatedTrip;
        }
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      if (e.statusCode == 409) {
        _stopLocalGpsListeners();
        setState(() {
          _activeTrip = null;
          _connectionStatus = 'Connected';
          _errorMsg = e.message;
        });
      } else {
        setState(() {
          _connectionStatus = 'Connected';
          _errorMsg = e.message;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() => _connectionStatus = 'Offline (Retrying)');
      }
    } finally {
      _sendingLocation = false;
    }
  }

  Future<void> _endTrip() async {
    if (_busyAction || _activeTrip == null) return;
    setState(() {
      _busyAction = true;
      _errorMsg = '';
    });

    final tripId = _activeTrip!['trip_id'] ?? _activeTrip!['id'];
    _stopLocalGpsListeners();

    try {
      final res = await ApiClient.post('/tracking/driver/end-trip', {
        'trip_id': tripId,
      });
      if (!mounted) return;
      final ended = res['trip'] as Map<String, dynamic>?;
      setState(() {
        _activeTrip = null;
        _latestTrip = ended ?? _latestTrip;
        _connectionStatus = 'Connected';
        _statusBanner = res['message']?.toString() ?? 'Trip ended. GPS location sharing stopped.';
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _errorMsg = e.message);
    } catch (_) {
      if (mounted) {
        setState(() {
          _connectionStatus = 'Offline (Retrying)';
          _errorMsg = 'GPS listener stopped locally, but network is offline while ending trip on server. Tap End Trip again once online.';
        });
      }
    } finally {
      if (mounted) setState(() => _busyAction = false);
    }
  }

  String _permissionLabel() {
    if (!_gpsServiceEnabled) return 'GPS Turned Off';
    switch (_permission) {
      case LocationPermission.always:
      case LocationPermission.whileInUse:
        return 'Granted';
      case LocationPermission.deniedForever:
        return 'Denied Permanently';
      case LocationPermission.denied:
      case LocationPermission.unableToDetermine:
        return 'Permission Required';
    }
  }

  Color _permissionBg() {
    if (!_gpsServiceEnabled || !_hasLocationPermission()) {
      return _permission == LocationPermission.deniedForever ? GmuColors.rose50 : GmuColors.amber50;
    }
    return GmuColors.emerald50;
  }

  Color _permissionFg() {
    if (!_gpsServiceEnabled || !_hasLocationPermission()) {
      return _permission == LocationPermission.deniedForever ? GmuColors.rose700 : GmuColors.amber800;
    }
    return GmuColors.emerald800;
  }

  @override
  Widget build(BuildContext context) {
    final bool isActive = _activeTrip != null;
    final String trackingLabel = isActive
        ? (_gpsStreamActive ? 'LIVE SHARING ACTIVE' : 'TRIP ACTIVE (GPS PAUSED)')
        : (_latestTrip != null && (_latestTrip!['status']?.toString() ?? '') == 'ENDED'
            ? 'TRIP ENDED'
            : 'NOT STARTED');

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        PageHeader(
          title: 'Live Trip Tracking',
          subtitle: 'Explicitly start or end your assigned bus trip to share real-time GPS location with students',
          onBack: widget.onBack,
          actions: [
            OutlinedButton.icon(
              onPressed: _loading ? null : _initScreen,
              icon: const Icon(Icons.refresh, size: 16),
              label: const Text('Refresh', style: TextStyle(fontSize: 12)),
            ),
          ],
        ),
        const SizedBox(height: 16),
        if (_loading)
          const SizedBox(
            height: 220,
            child: Center(child: CircularProgressIndicator(color: GmuColors.maroon)),
          )
        else ...[
          // Transparent Location Disclosure Notice
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: GmuColors.blue50,
              borderRadius: BorderRadius.circular(12),
              border: Border.all(color: GmuColors.blue200),
            ),
            child: const Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Icon(Icons.privacy_tip_outlined, color: GmuColors.blue700, size: 18),
                SizedBox(width: 10),
                Expanded(
                  child: Text(
                    'Transparent GPS Sharing: Your location is transmitted only after you tap "Start Bus Trip & Share Live GPS" and stops immediately when you tap "End Trip & Stop Sharing".',
                    style: TextStyle(fontSize: 12, color: GmuColors.blue800, height: 1.4),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),

          if (_errorMsg.isNotEmpty) ...[
            Container(
              width: double.infinity,
              margin: const EdgeInsets.only(bottom: 14),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: GmuColors.rose50,
                borderRadius: BorderRadius.circular(10),
                border: Border.all(color: GmuColors.rose200),
              ),
              child: Text(_errorMsg, style: const TextStyle(color: GmuColors.rose700, fontSize: 12, fontWeight: FontWeight.w600)),
            ),
          ],

          if (_statusBanner.isNotEmpty) ...[
            Container(
              width: double.infinity,
              margin: const EdgeInsets.only(bottom: 14),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: GmuColors.emerald50,
                borderRadius: BorderRadius.circular(10),
                border: Border.all(color: GmuColors.emerald200),
              ),
              child: Text(_statusBanner, style: const TextStyle(color: GmuColors.emerald800, fontSize: 12, fontWeight: FontWeight.w600)),
            ),
          ],

          // Assigned Bus & Status Card
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(18),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: isActive ? GmuColors.emerald600 : GmuColors.slate200, width: isActive ? 1.8 : 1),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    _statusChip(
                      'GPS: ${_permissionLabel()}',
                      _permissionBg(),
                      _permissionFg(),
                      Icons.gps_fixed,
                    ),
                    _statusChip(
                      'Network: $_connectionStatus',
                      _connectionStatus.startsWith('Offline') ? GmuColors.amber50 : GmuColors.slate100,
                      _connectionStatus.startsWith('Offline') ? GmuColors.amber800 : GmuColors.slate700,
                      Icons.wifi,
                    ),
                    _statusChip(
                      trackingLabel,
                      isActive ? GmuColors.emerald50 : GmuColors.slate100,
                      isActive ? GmuColors.emerald800 : GmuColors.slate700,
                      isActive ? Icons.sensors : Icons.stop_circle_outlined,
                    ),
                  ],
                ),
                const Divider(height: 24, color: GmuColors.slate100),

                if (_bus == null)
                  const Text(
                    'No active bus is assigned to your driver profile. Ask the Administrator to assign a bus before starting a trip.',
                    style: TextStyle(fontSize: 13, color: GmuColors.rose700, fontWeight: FontWeight.w600),
                  )
                else ...[
                  Text(
                    '${_bus!['bus_number'] ?? 'Bus'} (${_bus!['registration_number'] ?? ''})',
                    style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800, fontFamily: 'serif', color: GmuColors.slate900),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    'Route: ${_bus!['bus_route'] ?? 'Route Not Assigned'}',
                    style: const TextStyle(fontSize: 12.5, color: GmuColors.slate600),
                  ),
                  const SizedBox(height: 16),

                  // Action Buttons
                  Wrap(
                    spacing: 10,
                    runSpacing: 10,
                    children: [
                      if (!isActive)
                        ElevatedButton.icon(
                          onPressed: _busyAction ? null : _startTrip,
                          style: ElevatedButton.styleFrom(
                            backgroundColor: GmuColors.maroon,
                            foregroundColor: GmuColors.gold,
                            padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 13),
                          ),
                          icon: const Icon(Icons.play_arrow_rounded, size: 20),
                          label: Text(
                            _busyAction ? 'Starting Trip...' : 'Start Bus Trip & Share Live GPS',
                            style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
                          ),
                        )
                      else ...[
                        if (!_gpsStreamActive)
                          ElevatedButton.icon(
                            onPressed: _busyAction
                                ? null
                                : () async {
                                    if (await _ensurePermissionForTrip()) {
                                      await _beginGpsStreamAndUploads();
                                    }
                                  },
                            style: ElevatedButton.styleFrom(
                              backgroundColor: GmuColors.maroon,
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 13),
                            ),
                            icon: const Icon(Icons.gps_fixed, size: 18),
                            label: const Text('Resume GPS Sharing', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13)),
                          ),
                        ElevatedButton.icon(
                          onPressed: _busyAction ? null : _endTrip,
                          style: ElevatedButton.styleFrom(
                            backgroundColor: GmuColors.rose600,
                            foregroundColor: Colors.white,
                            padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 13),
                          ),
                          icon: const Icon(Icons.stop_rounded, size: 20),
                          label: Text(
                            _busyAction ? 'Ending Trip...' : 'End Trip & Stop Sharing',
                            style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
                          ),
                        ),
                      ],
                      if (!_gpsServiceEnabled && !kIsWeb)
                        OutlinedButton.icon(
                          onPressed: () => Geolocator.openLocationSettings(),
                          icon: const Icon(Icons.settings, size: 16),
                          label: const Text('Open GPS Settings', style: TextStyle(fontSize: 12)),
                        ),
                      if (_permission == LocationPermission.deniedForever && !kIsWeb)
                        OutlinedButton.icon(
                          onPressed: () => Geolocator.openAppSettings(),
                          icon: const Icon(Icons.admin_panel_settings_outlined, size: 16),
                          label: const Text('Open App Permissions', style: TextStyle(fontSize: 12)),
                        )
                      else if (!_hasLocationPermission() && _gpsServiceEnabled)
                        OutlinedButton.icon(
                          onPressed: _ensurePermissionForTrip,
                          icon: const Icon(Icons.my_location, size: 16),
                          label: const Text('Grant GPS Permission', style: TextStyle(fontSize: 12)),
                        ),
                    ],
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 14),

          // Live Coordinates Telemetry Box
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(18),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: GmuColors.slate200),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('CURRENT TRIP GPS TELEMETRY', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800, color: GmuColors.slate500, letterSpacing: 0.6)),
                const SizedBox(height: 12),
                if (_latestPosition != null || (_latestTrip?['latitude'] != null && _latestTrip?['longitude'] != null))
                  Wrap(
                    spacing: 12,
                    runSpacing: 12,
                    children: [
                      _telemetryTile(
                        'TRIP ID',
                        '#${_activeTrip?['trip_id'] ?? _latestTrip?['trip_id'] ?? '-'}',
                      ),
                      _telemetryTile(
                        'LATITUDE',
                        (_latestPosition?.latitude ?? double.tryParse((_latestTrip?['latitude'] ?? '').toString()) ?? 0).toStringAsFixed(6),
                      ),
                      _telemetryTile(
                        'LONGITUDE',
                        (_latestPosition?.longitude ?? double.tryParse((_latestTrip?['longitude'] ?? '').toString()) ?? 0).toStringAsFixed(6),
                      ),
                      _telemetryTile(
                        'ACCURACY',
                        '${(_latestPosition?.accuracy ?? double.tryParse((_latestTrip?['accuracy_meters'] ?? '').toString()) ?? 0).toStringAsFixed(1)} m',
                      ),
                      _telemetryTile(
                        'LAST UPDATED',
                        _latestTrip?['location_updated_at_ist']?.toString() ??
                            (_lastSentAt != null
                                ? '${_lastSentAt!.hour.toString().padLeft(2, '0')}:${_lastSentAt!.minute.toString().padLeft(2, '0')}:${_lastSentAt!.second.toString().padLeft(2, '0')}'
                                : 'Pending fix'),
                      ),
                    ],
                  )
                else
                  const Text(
                    'No GPS coordinates recorded yet. Tap "Start Bus Trip & Share Live GPS" to begin broadcasting live phone GPS coordinates.',
                    style: TextStyle(fontSize: 12.5, color: GmuColors.slate500),
                  ),
              ],
            ),
          ),
        ],
      ],
    );
  }

  Widget _statusChip(String label, Color bg, Color fg, IconData icon) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(999)),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 13.5, color: fg),
          const SizedBox(width: 5),
          Text(label, style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: fg)),
        ],
      ),
    );
  }

  Widget _telemetryTile(String label, String value) {
    return Container(
      width: 155,
      padding: const EdgeInsets.all(11),
      decoration: BoxDecoration(
        color: GmuColors.slate50,
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: GmuColors.slate100),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: const TextStyle(fontSize: 10, fontWeight: FontWeight.w800, color: GmuColors.slate400)),
          const SizedBox(height: 4),
          Text(value, style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w700, fontFamily: 'monospace', color: GmuColors.slate900)),
        ],
      ),
    );
  }
}
