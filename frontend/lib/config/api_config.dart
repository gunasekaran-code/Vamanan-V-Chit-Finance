class ApiConfig {
  static const String baseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'https://www.vamananvchitsandfinance.com/backend/', 
 // defaultValue: 'http://localhost:8888/backend/',
  );
  static String get normalizedBaseUrl => baseUrl.replaceAll(RegExp(r'/+$'), '');
}