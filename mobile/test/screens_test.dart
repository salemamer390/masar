import 'dart:io';
import 'dart:typed_data';
import 'dart:ui' as ui;
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:masar_mobile/app.dart';
import 'package:masar_mobile/core/api.dart';
import 'package:masar_mobile/core/theme.dart';
import 'package:masar_mobile/features/employee.dart';
import 'package:masar_mobile/features/module_page.dart';
import 'package:masar_mobile/features/shell.dart';
import 'package:masar_mobile/main_preview.dart';

// Renders every screen to PNG when SHOT_DIR is set (offline preview data only).
final shotDir = Platform.environment['SHOT_DIR'];
final key = GlobalKey();

Future<ByteData> bytes(String path) async => ByteData.view(Uint8List.fromList(await File(path).readAsBytes()).buffer);

Future<void> loadFonts() async {
  final cairo = FontLoader('Cairo')
    ..addFont(bytes('assets/fonts/cairo-regular.ttf'))
    ..addFont(bytes('assets/fonts/cairo-bold.ttf'));
  await cairo.load();
  final icons = FontLoader('MaterialIcons')..addFont(bytes('${Platform.environment['FLUTTER_ROOT'] ?? '/tmp/flutter'}/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf'));
  await icons.load();
}

ApiClient previewApi() => ApiClient('https://offline-preview.invalid', client: PreviewTransport(), persistSession: false);

Widget wrap(Widget home) => RepaintBoundary(
  key: key,
  child: MaterialApp(
    debugShowCheckedModeBanner: false,
    theme: MasarTheme.light,
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    home: home,
  ),
);

Future<void> shoot(WidgetTester tester, String name, double w) async {
  await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 300)));
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pump(const Duration(milliseconds: 400));
  await tester.runAsync(() async {
    final boundary = key.currentContext!.findRenderObject() as RenderRepaintBoundary;
    final image = await boundary.toImage(pixelRatio: 2);
    final data = await image.toByteData(format: ui.ImageByteFormat.png);
    File('$shotDir/$name-${w.toInt()}.png').writeAsBytesSync(data!.buffer.asUint8List());
  });
}

Future<GeoFix> fakeFix() async => const GeoFix(30.0445, 31.2358, 12);

class LoginTransport extends http.BaseClient {
  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) async => http.StreamedResponse(
    Stream.value('{"csrf_token":"t","user":null,"permissions":[]}'.codeUnits),
    200,
    headers: {'content-type': 'application/json; charset=utf-8'},
  );
}

void main() {
  if (shotDir == null) return;
  setUpAll(() async {
    await loadFonts();
    Directory(shotDir!).createSync(recursive: true);
  });
  for (final w in [390.0, 360.0, 320.0]) {
    Future<void> size(WidgetTester t) async {
      t.view.physicalSize = Size(w * 2, 844 * 2);
      t.view.devicePixelRatio = 2;
      addTearDown(t.view.reset);
    }

    testWidgets('login $w', (t) async {
      await size(t);
      await t.pumpWidget(RepaintBoundary(key: key, child: MasarApp(api: ApiClient('https://x.test', persistSession: false, client: LoginTransport()))));
      await t.pump(const Duration(milliseconds: 300));
      await shoot(t, '01-login', w);
    });
    testWidgets('employee $w', (t) async {
      await size(t);
      final api = previewApi();
      final session = {'user': {'id': 2, 'name': 'أحمد حسن', 'role': 'employee', 'employee_id': 101}, 'permissions': ['requests.create']};
      await t.pumpWidget(wrap(EmployeeShell(api: api, session: session, onLogout: () async {}, onExpired: () {}, locate: fakeFix)));
      await shoot(t, '10-emp-home', w);
      await t.tap(find.byKey(const Key('punch-in')));
      await t.pump();
      await shoot(t, '11-emp-punched-in', w);
      for (final e in [('حضوري', '12-emp-attendance'), ('إجازاتي', '13-emp-leaves'), ('طلباتي', '14-emp-requests'), ('مسير الراتب', '15-emp-payslips')]) {
        await t.tap(find.descendant(of: find.byType(NavigationBar), matching: find.text(e.$1)));
        await shoot(t, e.$2, w);
        if (e.$1 == 'طلباتي') {
          await t.tap(find.byKey(const Key('new-request')));
          await t.pump();
          await shoot(t, '16-emp-new-request', w);
          Navigator.of(t.element(find.byType(Scaffold).last)).pop();
          await t.pump();
        }
      }
    });
    testWidgets('hr $w', (t) async {
      await size(t);
      final api = previewApi();
      final session = {'user': {'id': 1, 'name': 'مدير', 'role': 'company_manager'}, 'permissions': previewPermissions};
      await t.pumpWidget(wrap(AppShell(api: api, session: session, onLogout: () async {}, onExpired: () {})));
      await shoot(t, '20-hr-dashboard', w);
      var i = 30;
      for (final m in Module.all.where((m) => m.path != 'dashboard')) {
        await t.pumpWidget(wrap(Scaffold(appBar: AppBar(title: Text(m.title)), body: ModulePage(key: ValueKey(m.path), module: m, api: api, permissions: previewPermissions, onExpired: () {}))));
        await shoot(t, '${i++}-hr-${m.path}', w);
      }
      await t.pumpWidget(wrap(Scaffold(appBar: AppBar(title: const Text('موقع العمل')), body: GeofencePage(api: api, locate: fakeFix))));
      await shoot(t, '45-hr-geofence', w);
      await t.pumpWidget(wrap(AppShell(api: api, session: session, onLogout: () async {}, onExpired: () {})));
      await t.tap(find.descendant(of: find.byType(NavigationBar), matching: find.text('المزيد')));
      await shoot(t, '46-hr-more', w);
    });
  }
}
