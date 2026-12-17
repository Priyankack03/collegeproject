import 'dart:convert';
import 'dart:typed_data';
import 'package:http/http.dart' as http;
import 'package:http_parser/http_parser.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'web_browser_stub.dart' if (dart.library.js_interop) 'web_browser_impl.dart';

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
  static const String defaultHotspotUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://172.24.238.105:5000',
  );
  static const String _tokenKey = 'college_fuel_token';
  static const String _serverUrlKey = 'gmu_server_url';

  static String? _cachedToken;
  static String _customServerUrl = '';

  static Future<void> init() async {
    final prefs = await SharedPreferences.getInstance();
    _cachedToken = prefs.getString(_tokenKey);
    _customServerUrl = prefs.getString(_serverUrlKey) ?? '';
  }

  static String getServerUrl() {
    if (_customServerUrl.isNotEmpty) {
      return _customServerUrl.replaceAll(RegExp(r'/+$'), '');
    }
    // Same-origin /api when hosted on port 3000 or 5000; if running on random debug port, target :5000
    return resolveBrowserServerUrl();
  }

  static String getDisplayServerUrl() {
    if (_customServerUrl.isNotEmpty) return _customServerUrl;
    return defaultHotspotUrl;
  }

  static Future<void> setServerUrl(String url) async {
    final prefs = await SharedPreferences.getInstance();
    final trimmed = url.trim().replaceAll(RegExp(r'/+$'), '');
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
    return srv.isEmpty ? '/api' : '$srv/api';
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
    final rawUrl = '$base$normalizedPath';
    final uri = Uri.parse(rawUrl);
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

  static Future<void> downloadPdfReport({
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
      triggerPdfDownload(res.bodyBytes, downloadFilename);
    } else {
      throw ApiException(res.statusCode, 'Failed to download PDF report.');
    }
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
      triggerPdfDownload(res.bodyBytes, downloadFilename);
      return null;
    } else {
      throw ApiException(res.statusCode, 'Failed to download Fuel Station PDF report.');
    }
  }

  static Future<bool> testHealthUrl(String baseServerUrl) async {
    final clean = baseServerUrl.trim().replaceAll(RegExp(r'/+$'), '');
    final res = await http.get(Uri.parse('$clean/api/health')).timeout(const Duration(seconds: 5));
    return res.statusCode == 200;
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
