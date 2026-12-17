import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:http/http.dart' as http;
import 'package:http_parser/http_parser.dart';
import 'package:shared_preferences/shared_preferences.dart';

class ServerHealthResult {
  final bool ok;
  final String testedUrl;
  final int? statusCode;
  final String message;

  const ServerHealthResult({
    required this.ok,
    required this.testedUrl,
    this.statusCode,
    required this.message,
  });
}

class ApiException implements Exception {
  final int statusCode;
  final String message;
  final List<String> details;

  ApiException(this.statusCode, this.message, [this.details = const []]);

  @override
  String toString() {
    if (details.isNotEmpty) {
      return '$message: ${details.join(" | ")}';
    }
    return message;
  }
}

class ApiClient {
  static const String defaultEmulatorUrl = 'http://10.0.2.2:5000';
  // Configurable at build time via: --dart-define=API_BASE_URL=http://<LAN_IP>:5000
  static const String configuredBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://172.24.238.105:5000',
  );
  static const String _tokenKey = 'college_fuel_token';
  static const String _serverUrlKey = 'gmu_server_url';

  static String? _cachedToken;
  static String _customServerUrl = '';
  static bool _isAndroidEmulator = false;

  static Future<void> init() async {
    final prefs = await SharedPreferences.getInstance();
    _cachedToken = prefs.getString(_tokenKey);
    _customServerUrl = prefs.getString(_serverUrlKey) ?? '';
    _isAndroidEmulator = await _detectAndroidEmulator();

    if (!kIsWeb && Platform.isAndroid && !_isAndroidEmulator && _customServerUrl.isNotEmpty) {
      final parsed = Uri.tryParse(normalizeServerUrl(_customServerUrl));
      final host = (parsed?.host ?? '').toLowerCase();
      if (host == 'localhost' || host == '127.0.0.1' || host == '10.0.2.2') {
        _customServerUrl = '';
        await prefs.remove(_serverUrlKey);
      }
    }
  }

  /// Detects QEMU Android emulator networking (10.0.2.x) so physical phones
  /// default to the laptop Wi-Fi IP while emulators preserve 10.0.2.2.
  static Future<bool> _detectAndroidEmulator() async {
    if (kIsWeb || !Platform.isAndroid) return false;
    try {
      final interfaces = await NetworkInterface.list(type: InternetAddressType.IPv4);
      for (final iface in interfaces) {
        for (final addr in iface.addresses) {
          if (addr.address.startsWith('10.0.2.')) {
            return true;
          }
        }
      }
    } catch (_) {}
    return false;
  }

  static String normalizeServerUrl(String raw) {
    var trimmed = raw.trim().replaceAll(RegExp(r'/+$'), '');
    if (trimmed.isEmpty) return '';
    if (trimmed.toLowerCase().endsWith('/api')) {
      trimmed = trimmed.substring(0, trimmed.length - 4);
    }
    if (!trimmed.startsWith('http://') && !trimmed.startsWith('https://')) {
      trimmed = 'http://$trimmed';
    }
    final parsed = Uri.tryParse(trimmed);
    if (parsed != null && !parsed.hasPort && parsed.host.isNotEmpty) {
      trimmed = parsed.replace(port: 5000).toString();
    }
    return trimmed.replaceAll(RegExp(r'/+$'), '');
  }

  static String get defaultHotspotUrl => normalizeServerUrl(configuredBaseUrl);

  static String getServerUrl() {
    if (_customServerUrl.isNotEmpty) {
      return normalizeServerUrl(_customServerUrl);
    }
    if (!kIsWeb && Platform.isAndroid) {
      return _isAndroidEmulator ? defaultEmulatorUrl : defaultHotspotUrl;
    }
    return 'http://127.0.0.1:5000';
  }

  static String getDisplayServerUrl() {
    if (_customServerUrl.isNotEmpty) return _customServerUrl;
    return getServerUrl();
  }

  static Future<void> setServerUrl(String url) async {
    final prefs = await SharedPreferences.getInstance();
    final trimmed = normalizeServerUrl(url);
    if (trimmed.isEmpty) {
      _customServerUrl = '';
      await prefs.remove(_serverUrlKey);
    } else {
      _customServerUrl = trimmed;
      await prefs.setString(_serverUrlKey, trimmed);
    }
  }

  static String getBaseApiUrl() {
    final srv = getServerUrl();
    return '$srv/api';
  }

  static String? get token => _cachedToken;

  static Future<void> setToken(String? token) async {
    _cachedToken = token;
    final prefs = await SharedPreferences.getInstance();
    if (token == null || token.isEmpty) {
      await prefs.remove(_tokenKey);
    } else {
      await prefs.setString(_tokenKey, token);
    }
  }

  static Map<String, String> _headers({bool json = true}) {
    final h = <String, String>{};
    if (json) h['Content-Type'] = 'application/json';
    if (_cachedToken != null && _cachedToken!.isNotEmpty) {
      h['Authorization'] = 'Bearer $_cachedToken';
    }
    return h;
  }

  static Uri _buildUri(String path, [Map<String, String>? queryParams]) {
    final base = getBaseApiUrl();
    final normalizedPath = path.startsWith('/') ? path : '/$path';
    final uri = Uri.parse('$base$normalizedPath');
    if (queryParams != null && queryParams.isNotEmpty) {
      return uri.replace(queryParameters: queryParams);
    }
    return uri;
  }

  static Future<Map<String, dynamic>> get(String path, {Map<String, String>? params}) async {
    final uri = _buildUri(path, params);
    final res = await http.get(uri, headers: _headers()).timeout(const Duration(seconds: 20));
    return _handleResponse(res);
  }

  static Future<Map<String, dynamic>> post(String path, [Map<String, dynamic>? body]) async {
    final uri = _buildUri(path);
    final res = await http
        .post(uri, headers: _headers(), body: body != null ? jsonEncode(body) : null)
        .timeout(const Duration(seconds: 20));
    return _handleResponse(res);
  }

  static Future<Map<String, dynamic>> put(String path, [Map<String, dynamic>? body]) async {
    final uri = _buildUri(path);
    final res = await http
        .put(uri, headers: _headers(), body: body != null ? jsonEncode(body) : null)
        .timeout(const Duration(seconds: 20));
    return _handleResponse(res);
  }

  static Future<Map<String, dynamic>> delete(String path) async {
    final uri = _buildUri(path);
    final res = await http.delete(uri, headers: _headers()).timeout(const Duration(seconds: 20));
    return _handleResponse(res);
  }

  static Future<Map<String, dynamic>> uploadMultipart(
    String path, {
    required String fieldName,
    required Uint8List bytes,
    required String filename,
  }) async {
    final uri = _buildUri(path);
    final request = http.MultipartRequest('POST', uri);
    if (_cachedToken != null && _cachedToken!.isNotEmpty) {
      request.headers['Authorization'] = 'Bearer $_cachedToken';
    }
    final ext = filename.split('.').last.toLowerCase();
    final subtype = (ext == 'jpg' || ext == 'jpeg')
        ? 'jpeg'
        : ext == 'png'
            ? 'png'
            : ext == 'webp'
                ? 'webp'
                : ext == 'pdf'
                    ? 'pdf'
                    : 'jpeg';
    request.files.add(
      http.MultipartFile.fromBytes(
        fieldName,
        bytes,
        filename: filename,
        contentType: MediaType(ext == 'pdf' ? 'application' : 'image', subtype),
      ),
    );
    final streamed = await request.send().timeout(const Duration(seconds: 30));
    final res = await http.Response.fromStream(streamed);
    return _handleResponse(res);
  }

  static String billImageUrl(String filename) {
    final base = getBaseApiUrl();
    final t = Uri.encodeComponent(_cachedToken ?? '');
    return '$base/bills/${Uri.encodeComponent(filename)}?token=$t';
  }

  static Future<String> downloadPdfReport({
    required String period,
    int offset = 0,
    String? startDate,
    String? endDate,
    required String downloadFilename,
  }) async {
    final params = <String, String>{};
    if (startDate != null && startDate.isNotEmpty && endDate != null && endDate.isNotEmpty) {
      params['start_date'] = startDate;
      params['end_date'] = endDate;
    } else {
      params['period'] = period;
      params['offset'] = offset.toString();
    }
    final uri = _buildUri('/reports/fuel-pdf', params);
    final res = await http.get(uri, headers: _headers(json: false)).timeout(const Duration(seconds: 30));
    if (res.statusCode >= 200 && res.statusCode < 300) {
      final outFile = File('${Directory.systemTemp.path}/$downloadFilename');
      await outFile.writeAsBytes(res.bodyBytes);
      return outFile.path;
    }
    throw ApiException(res.statusCode, 'Failed to download PDF report.');
  }

  static Future<String?> downloadBunkPdfReport({
    required String period,
    int offset = 0,
    required String downloadFilename,
  }) async {
    final uri = _buildUri('/bunk/reports/pdf', {
      'period': period,
      'offset': offset.toString(),
    });
    final res = await http.get(uri, headers: _headers(json: false)).timeout(const Duration(seconds: 30));
    if (res.statusCode >= 200 && res.statusCode < 300) {
      final outFile = File('${Directory.systemTemp.path}/$downloadFilename');
      await outFile.writeAsBytes(res.bodyBytes);
      return outFile.path;
    }
    throw ApiException(res.statusCode, 'Failed to download Fuel Station PDF report.');
  }

  static Future<ServerHealthResult> testHealthDetailed(String baseServerUrl) async {
    final clean = normalizeServerUrl(baseServerUrl);
    if (clean.isEmpty) {
      return const ServerHealthResult(
        ok: false,
        testedUrl: '',
        message: 'Enter the laptop IP address (e.g. http://172.24.238.105:5000).',
      );
    }
    final healthUrl = '$clean/api/health';
    final uri = Uri.tryParse(healthUrl);
    if (uri == null || uri.host.isEmpty) {
      return ServerHealthResult(
        ok: false,
        testedUrl: healthUrl,
        message: 'Invalid Server URL: $clean',
      );
    }
    try {
      final res = await http.get(uri).timeout(const Duration(seconds: 6));
      if (res.statusCode == 200) {
        String engineInfo = '';
        try {
          final parsed = jsonDecode(res.body);
          if (parsed is Map<String, dynamic> && parsed['engine'] != null) {
            engineInfo = ' (${parsed['engine']})';
          }
        } catch (_) {}
        return ServerHealthResult(
          ok: true,
          testedUrl: healthUrl,
          statusCode: 200,
          message: 'Connected to $healthUrl$engineInfo',
        );
      }
      String detail = 'HTTP ${res.statusCode}';
      try {
        final parsed = jsonDecode(res.body);
        if (parsed is Map<String, dynamic> && parsed['error'] != null) {
          detail = parsed['error'].toString();
        }
      } catch (_) {}
      return ServerHealthResult(
        ok: false,
        testedUrl: healthUrl,
        statusCode: res.statusCode,
        message: 'Backend reached at $healthUrl but returned HTTP ${res.statusCode}: $detail',
      );
    } on TimeoutException {
      return ServerHealthResult(
        ok: false,
        testedUrl: healthUrl,
        message:
            'Timed out connecting to $healthUrl. Verify phone and laptop share the same hotspot/Wi-Fi and Windows Firewall allows php.exe on port 5000.',
      );
    } on SocketException catch (e) {
      return ServerHealthResult(
        ok: false,
        testedUrl: healthUrl,
        message:
            'Network error reaching $healthUrl (${e.message}). Ensure start_backend.bat is running on 0.0.0.0:5000 and Windows Firewall allows port 5000.',
      );
    } catch (e) {
      return ServerHealthResult(
        ok: false,
        testedUrl: healthUrl,
        message: 'Unable to reach $healthUrl: $e',
      );
    }
  }

  static Future<bool> testHealthUrl(String baseServerUrl) async {
    final res = await testHealthDetailed(baseServerUrl);
    return res.ok;
  }

  static Map<String, dynamic> _handleResponse(http.Response res) {
    Map<String, dynamic> decoded = {};
    if (res.body.isNotEmpty) {
      try {
        final parsed = jsonDecode(res.body);
        if (parsed is Map<String, dynamic>) {
          decoded = parsed;
        }
      } catch (_) {}
    }

    if (res.statusCode >= 200 && res.statusCode < 300) {
      return decoded;
    }

    final errMsg = decoded['error']?.toString() ?? decoded['message']?.toString() ?? 'Request failed (${res.statusCode})';
    final rawDetails = decoded['details'];
    final details = rawDetails is List ? rawDetails.map((e) => e.toString()).toList() : <String>[];
    throw ApiException(res.statusCode, errMsg, details);
  }
}
