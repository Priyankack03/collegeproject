import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import '../services/api_client.dart';
import '../theme/gmu_theme.dart';
import '../widgets/page_header.dart';

class StudentLiveTrackingScreen extends StatefulWidget {
  final VoidCallback onBack;
  final VoidCallback? onGoBusRoute;
  final int initialBusId;

  const StudentLiveTrackingScreen({
    super.key,
    required this.onBack,
    this.onGoBusRoute,
    this.initialBusId = 0,
  });

  @override
  State<StudentLiveTrackingScreen> createState() => _StudentLiveTrackingScreenState();
}

class _StudentLiveTrackingScreenState extends State<StudentLiveTrackingScreen> {
  static const LatLng _defaultCampusCenter = LatLng(14.4644, 75.9218);

  final MapController _mapCtrl = MapController();

  String? _selectedStopName;
  List<Map<String, dynamic>> _buses = [];
  int? _selectedBusId;
  bool _loading = true;
  bool _fetching = false;
  bool _mapInitialized = false;
  String _errorMsg = '';
  Timer? _pollTimer;

  @override
  void initState() {
    super.initState();
    _selectedBusId = widget.initialBusId > 0 ? widget.initialBusId : null;
    _fetchLiveBuses();
    _pollTimer = Timer.periodic(const Duration(seconds: 6), (_) {
      _fetchLiveBuses(silent: true);
    });
  }

  @override
  void dispose() {
    _pollTimer?.cancel();
    super.dispose();
  }

  Future<void> _fetchLiveBuses({bool silent = false}) async {
    if (_fetching) return;
    _fetching = true;
    if (!silent) {
      setState(() {
        _loading = true;
        _errorMsg = '';
      });
    }
    try {
      final res = await ApiClient.get('/tracking/student/buses');
      final list = (res['buses'] as List?)?.cast<Map<String, dynamic>>() ?? [];
      final stop = res['selected_stop_name']?.toString();
      if (!mounted) return;

      int? nextBusId = _selectedBusId;
      if (list.isNotEmpty) {
        final hasMatch = nextBusId != null && list.any((b) => (b['bus_id'] as num?)?.toInt() == nextBusId);
        if (!hasMatch) {
          final liveFirst = list.where((b) => b['tracking_status'] == 'LIVE').toList();
          nextBusId = ((liveFirst.isNotEmpty ? liveFirst.first : list.first)['bus_id'] as num?)?.toInt();
        }
      } else {
        nextBusId = null;
      }

      setState(() {
        _selectedStopName = stop;
        _buses = list;
        _selectedBusId = nextBusId;
        _errorMsg = '';
      });

      final active = _currentBus();
      final pos = _coordsFor(active);
      if (pos != null && !_mapInitialized) {
        _mapInitialized = true;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) _mapCtrl.move(pos, 15.0);
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _errorMsg = e.message);
    } catch (_) {
      if (mounted && !silent) {
        setState(() => _errorMsg = 'Unable to reach backend server for live tracking updates.');
      }
    } finally {
      _fetching = false;
      if (mounted && !silent) setState(() => _loading = false);
    }
  }

  Map<String, dynamic>? _currentBus() {
    if (_buses.isEmpty) return null;
    if (_selectedBusId != null) {
      for (final b in _buses) {
        if ((b['bus_id'] as num?)?.toInt() == _selectedBusId) return b;
      }
    }
    return _buses.first;
  }

  LatLng? _coordsFor(Map<String, dynamic>? bus) {
    if (bus == null) return null;
    final lat = double.tryParse((bus['latitude'] ?? '').toString());
    final lng = double.tryParse((bus['longitude'] ?? '').toString());
    if (lat == null || lng == null) return null;
    return LatLng(lat, lng);
  }

  ({String label, Color bg, Color fg, Color border, IconData icon}) _statusMeta(String raw, int? ageSec) {
    switch (raw.toUpperCase()) {
      case 'LIVE':
        return (
          label: ageSec != null ? 'LIVE • ${ageSec}s ago' : 'LIVE',
          bg: GmuColors.emerald50,
          fg: GmuColors.emerald800,
          border: GmuColors.emerald200,
          icon: Icons.sensors,
        );
      case 'OFFLINE':
        return (
          label: ageSec != null ? 'OFFLINE • ${ageSec}s ago' : 'OFFLINE',
          bg: GmuColors.amber50,
          fg: GmuColors.amber800,
          border: GmuColors.amber200,
          icon: Icons.signal_wifi_bad_outlined,
        );
      case 'TRIP_ENDED':
        return (
          label: 'TRIP ENDED',
          bg: GmuColors.rose50,
          fg: GmuColors.rose700,
          border: GmuColors.rose200,
          icon: Icons.stop_circle_outlined,
        );
      case 'LOCATION_UNAVAILABLE':
      default:
        return (
          label: 'LOCATION UNAVAILABLE',
          bg: GmuColors.slate100,
          fg: GmuColors.slate700,
          border: GmuColors.slate300,
          icon: Icons.location_off_outlined,
        );
    }
  }

  @override
  Widget build(BuildContext context) {
    final current = _currentBus();
    final coords = _coordsFor(current);
    final rawStatus = current?['tracking_status']?.toString() ?? 'LOCATION_UNAVAILABLE';
    final ageSec = (current?['seconds_since_update'] as num?)?.toInt();
    final meta = _statusMeta(rawStatus, ageSec);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        PageHeader(
          title: 'Live Bus Tracking',
          subtitle: 'Real-time GPS map of your assigned GMU bus route (auto-refreshes every 6 seconds)',
          onBack: widget.onBack,
          actions: [
            OutlinedButton.icon(
              onPressed: _loading ? null : () => _fetchLiveBuses(),
              icon: const Icon(Icons.refresh, size: 16),
              label: const Text('Refresh', style: TextStyle(fontSize: 12)),
            ),
            if (coords != null)
              ElevatedButton.icon(
                onPressed: () => _mapCtrl.move(coords, 15.5),
                style: ElevatedButton.styleFrom(backgroundColor: GmuColors.maroon, foregroundColor: GmuColors.gold),
                icon: const Icon(Icons.my_location, size: 16),
                label: const Text('Center on Bus', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12)),
              ),
          ],
        ),
        const SizedBox(height: 16),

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

        if (_loading)
          const SizedBox(height: 280, child: Center(child: CircularProgressIndicator(color: GmuColors.maroon)))
        else if (_selectedStopName == null || _selectedStopName!.isEmpty)
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(24),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: GmuColors.slate200),
            ),
            child: Column(
              children: [
                const Icon(Icons.location_on_outlined, size: 42, color: GmuColors.maroon),
                const SizedBox(height: 10),
                const Text(
                  'Select Your Pickup Stop First',
                  style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800, fontFamily: 'serif', color: GmuColors.slate900),
                ),
                const SizedBox(height: 6),
                const Text(
                  'For privacy and route security, you can track only active buses assigned to your pickup stop.',
                  textAlign: TextAlign.center,
                  style: TextStyle(fontSize: 12.5, color: GmuColors.slate500),
                ),
                if (widget.onGoBusRoute != null) ...[
                  const SizedBox(height: 14),
                  ElevatedButton.icon(
                    onPressed: widget.onGoBusRoute,
                    style: ElevatedButton.styleFrom(backgroundColor: GmuColors.maroon, foregroundColor: GmuColors.gold),
                    icon: const Icon(Icons.route_outlined, size: 17),
                    label: const Text('Go to Bus Route & Choose Stop', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12.5)),
                  ),
                ],
              ],
            ),
          )
        else if (_buses.isEmpty)
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(24),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: GmuColors.slate200),
            ),
            child: Text(
              'No active bus is currently assigned to your pickup stop "$_selectedStopName".',
              style: const TextStyle(fontSize: 13, color: GmuColors.slate600),
            ),
          )
        else ...[
          // Authorized Bus Selector & Pickup Stop Header
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(12),
              border: Border.all(color: GmuColors.slate200),
            ),
            child: Wrap(
              alignment: WrapAlignment.spaceBetween,
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: 12,
              runSpacing: 10,
              children: [
                Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Pickup Stop: $_selectedStopName',
                      style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w800, color: GmuColors.slate900),
                    ),
                    const SizedBox(height: 3),
                    Text(
                      'Route: ${current?['route_name'] ?? ''}',
                      style: const TextStyle(fontSize: 12, color: GmuColors.slate600),
                    ),
                  ],
                ),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 6),
                  decoration: BoxDecoration(
                    color: meta.bg,
                    borderRadius: BorderRadius.circular(999),
                    border: Border.all(color: meta.border),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(meta.icon, size: 14, color: meta.fg),
                      const SizedBox(width: 5),
                      Text(meta.label, style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800, color: meta.fg)),
                    ],
                  ),
                ),
              ],
            ),
          ),
          if (_buses.length > 1) ...[
            const SizedBox(height: 10),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: _buses.map((b) {
                final bid = (b['bus_id'] as num?)?.toInt();
                final selected = bid == _selectedBusId;
                return ChoiceChip(
                  label: Text('${b['bus_number']} (${b['tracking_status']})', style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: selected ? GmuColors.gold : GmuColors.slate700)),
                  selected: selected,
                  selectedColor: GmuColors.maroon,
                  backgroundColor: Colors.white,
                  onSelected: (_) {
                    setState(() => _selectedBusId = bid);
                    final targetPos = _coordsFor(b);
                    if (targetPos != null) _mapCtrl.move(targetPos, 15.0);
                  },
                );
              }).toList(),
            ),
          ],
          const SizedBox(height: 14),

          // Interactive OpenStreetMap View
          Container(
            height: 360,
            width: double.infinity,
            clipBehavior: Clip.antiAlias,
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: GmuColors.slate200),
            ),
            child: Stack(
              children: [
                FlutterMap(
                  mapController: _mapCtrl,
                  options: MapOptions(
                    initialCenter: coords ?? _defaultCampusCenter,
                    initialZoom: coords != null ? 15.0 : 12.5,
                  ),
                  children: [
                    TileLayer(
                      urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                      userAgentPackageName: 'com.example.college_bus_driver_app',
                    ),
                    if (coords != null)
                      MarkerLayer(
                        markers: [
                          Marker(
                            point: coords,
                            width: 110,
                            height: 68,
                            child: Column(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                                  decoration: BoxDecoration(
                                    color: GmuColors.maroon,
                                    borderRadius: BorderRadius.circular(999),
                                    boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 4)],
                                  ),
                                  child: Text(
                                    current?['bus_number']?.toString() ?? 'BUS',
                                    style: const TextStyle(fontSize: 10.5, fontWeight: FontWeight.w800, color: GmuColors.gold),
                                  ),
                                ),
                                const SizedBox(height: 2),
                                Container(
                                  padding: const EdgeInsets.all(6),
                                  decoration: BoxDecoration(
                                    color: rawStatus == 'LIVE' ? GmuColors.emerald600 : GmuColors.maroon,
                                    shape: BoxShape.circle,
                                    border: Border.all(color: Colors.white, width: 2.2),
                                    boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 5)],
                                  ),
                                  child: const Icon(Icons.directions_bus, color: Colors.white, size: 18),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                  ],
                ),
                if (coords == null)
                  Positioned(
                    left: 14,
                    right: 14,
                    bottom: 14,
                    child: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      decoration: BoxDecoration(
                        color: Colors.white.withValues(alpha: 0.94),
                        borderRadius: BorderRadius.circular(10),
                        border: Border.all(color: GmuColors.slate200),
                      ),
                      child: Text(
                        rawStatus == 'TRIP_ENDED'
                            ? 'The driver has ended the trip. No active GPS signal is currently broadcasting.'
                            : 'Live GPS coordinates are not available yet. Location will appear here as soon as the driver starts sharing.',
                        textAlign: TextAlign.center,
                        style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: GmuColors.slate700),
                      ),
                    ),
                  ),
              ],
            ),
          ),
          const SizedBox(height: 14),

          // Live Bus Details Summary
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: GmuColors.slate200),
            ),
            child: Wrap(
              spacing: 12,
              runSpacing: 12,
              children: [
                _infoTile('BUS', '${current?['bus_number'] ?? '-'} (${current?['registration_number'] ?? ''})'),
                _infoTile('DRIVER', current?['driver_name']?.toString() ?? 'Assigned Driver'),
                _infoTile('PICKUP STOP', current?['pickup_stop_name']?.toString() ?? (_selectedStopName ?? '-')),
                _infoTile('LAST UPDATED (IST)', current?['location_updated_at_ist']?.toString() ?? 'Not yet reported'),
                _infoTile(
                  'COORDINATES',
                  coords != null ? '${coords.latitude.toStringAsFixed(5)}, ${coords.longitude.toStringAsFixed(5)}' : 'Unavailable',
                ),
                _infoTile(
                  'SPEED',
                  current?['speed_mps'] != null
                      ? '${(((current!['speed_mps'] as num).toDouble()) * 3.6).toStringAsFixed(1)} km/h'
                      : '—',
                ),
              ],
            ),
          ),
        ],
      ],
    );
  }

  Widget _infoTile(String label, String value) {
    return Container(
      width: 210,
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
          Text(value, style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w700, color: GmuColors.slate900)),
        ],
      ),
    );
  }
}
