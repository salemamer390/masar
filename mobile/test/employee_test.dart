import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:masar_mobile/app.dart';
import 'package:masar_mobile/core/api.dart';
import 'package:masar_mobile/features/employee.dart';

void main() {
  test('employee session detection', () {
    expect(isEmployeeSession({'user': {'role': 'employee', 'employee_id': 5}, 'permissions': []}), true);
    expect(isEmployeeSession({'user': {'role': 'hr', 'employee_id': 5}, 'permissions': ['employees.view']}), false);
    expect(isEmployeeSession({'user': {'role': 'hr', 'employee_id': null}, 'permissions': []}), false);
  });

  testWidgets('punch sends location, shows server errors and blocks mocked locations', (tester) async {
    final posts = <Map>[];
    var reject = false;
    final api = ApiClient('https://c.test', persistSession: false, client: MockClient((r) async {
      http.Response j(Object o, [int s = 200]) => http.Response(jsonEncode(o), s, headers: {'content-type': 'application/json; charset=utf-8'});
      if (r.url.path.endsWith('/me/punch')) {
        posts.add(jsonDecode(r.body));
        return reject ? j({'message': 'أنت خارج نطاق موقع العمل'}, 422) : j({'success': true, 'message': 'تم تسجيل حضورك.', 'distance_m': 10});
      }
      return j({'data': {'employee': {'name': 'س', 'job': '', 'shift_start': '09:00', 'shift_end': '17:00'}, 'today': null, 'geofence': {'configured': false}, 'date': '2026-11-28'}});
    }));
    var mocked = false;
    await tester.pumpWidget(MaterialApp(
      locale: const Locale('ar'),
      home: Scaffold(body: PunchHome(api: api, onExpired: () {}, locate: () async => GeoFix(30.1, 31.2, 8, mocked: mocked))),
    ));
    await tester.pumpAndSettle();
    mocked = true;
    await tester.tap(find.byKey(const Key('punch-in')));
    await tester.pumpAndSettle();
    expect(posts, isEmpty);
    expect(find.textContaining('موقع وهمي'), findsOneWidget);
    mocked = false;
    reject = true;
    await tester.tap(find.byKey(const Key('punch-in')));
    await tester.pumpAndSettle();
    expect(posts.single['latitude'], 30.1);
    expect(posts.single['direction'], 'in');
    expect(find.textContaining('خارج نطاق'), findsOneWidget);
  });
}
