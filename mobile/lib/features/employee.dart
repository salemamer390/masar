import 'dart:typed_data';
import 'package:flutter/material.dart';
import 'package:geolocator/geolocator.dart';
import 'package:share_plus/share_plus.dart';
import '../app.dart';
import '../core/api.dart';
import '../core/theme.dart';
import '../shared/widgets.dart';
import 'record_form.dart';

/// A device location fix. Injectable so tests and the offline preview never touch GPS.
class GeoFix {
  final double lat, lng, accuracy;
  final bool mocked;
  const GeoFix(this.lat, this.lng, this.accuracy, {this.mocked = false});
}

typedef LocationProvider = Future<GeoFix> Function();

/// Asks for location permission only when the user presses a punch or location button.
Future<GeoFix> deviceLocation() async {
  if (!await Geolocator.isLocationServiceEnabled()) {
    throw const ApiException(0, 'خدمة الموقع (GPS) مغلقة. شغّلها من إعدادات الجهاز ثم حاول مرة أخرى.');
  }
  var permission = await Geolocator.checkPermission();
  if (permission == LocationPermission.denied) {
    permission = await Geolocator.requestPermission();
  }
  if (permission == LocationPermission.denied) {
    throw const ApiException(0, 'لم يُسمح للتطبيق بالوصول إلى الموقع. اسمح به لتسجيل الحضور.');
  }
  if (permission == LocationPermission.deniedForever) {
    throw const ApiException(0, 'إذن الموقع مرفوض نهائيًا. فعّله من إعدادات التطبيق في الجهاز.');
  }
  final p = await Geolocator.getCurrentPosition(
    locationSettings: const LocationSettings(accuracy: LocationAccuracy.best, timeLimit: Duration(seconds: 25)),
  );
  return GeoFix(p.latitude, p.longitude, p.accuracy, mocked: p.isMocked);
}

class EmployeeShell extends StatefulWidget {
  final ApiClient api;
  final Map<String, dynamic> session;
  final Future<void> Function() onLogout;
  final VoidCallback onExpired;
  final LocationProvider locate;
  const EmployeeShell({
    super.key,
    required this.api,
    required this.session,
    required this.onLogout,
    required this.onExpired,
    this.locate = deviceLocation,
  });
  @override
  State<EmployeeShell> createState() => _EmployeeShellState();
}

class _EmployeeShellState extends State<EmployeeShell> {
  int selected = 0;
  static const titles = ['الرئيسية', 'حضوري', 'إجازاتي', 'طلباتي', 'مسير الراتب'];
  static const icons = [Icons.fingerprint, Icons.access_time, Icons.event_note_outlined, Icons.assignment_outlined, Icons.payments_outlined];

  Future<void> logout() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('تسجيل الخروج؟'),
        content: const Text('ستنتهي الجلسة على هذا الجهاز.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('إلغاء')),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('خروج')),
        ],
      ),
    );
    if (ok == true) await widget.onLogout();
  }

  @override
  Widget build(BuildContext context) {
    final pages = <Widget>[
      PunchHome(api: widget.api, locate: widget.locate, onExpired: widget.onExpired),
      MyList(key: const ValueKey('att'), api: widget.api, path: 'me/attendance', onExpired: widget.onExpired, builder: attendanceTile, empty: 'لا توجد حركات حضور بعد'),
      MyList(key: const ValueKey('lv'), api: widget.api, path: 'me/leaves', onExpired: widget.onExpired, builder: leaveTile, empty: 'لا توجد إجازات مسجلة. تُسجَّل الإجازات من الموارد البشرية.'),
      MyRequests(api: widget.api, onExpired: widget.onExpired),
      Payslips(api: widget.api, onExpired: widget.onExpired),
    ];
    return Scaffold(
      appBar: AppBar(
        title: Text(titles[selected], style: const TextStyle(fontWeight: FontWeight.w800)),
        actions: [IconButton(tooltip: 'تسجيل الخروج', onPressed: logout, icon: const Icon(Icons.logout))],
      ),
      body: pages[selected],
      bottomNavigationBar: NavigationBar(
        selectedIndex: selected,
        onDestinationSelected: (i) => setState(() => selected = i),
        destinations: [for (var i = 0; i < titles.length; i++) NavigationDestination(icon: Icon(icons[i]), label: titles[i])],
      ),
    );
  }
}

Widget attendanceTile(Map r) {
  final inTime = r['check_in']?.toString() ?? '--';
  final outTime = r['check_out']?.toString() ?? '--';
  return Card(
    child: ListTile(
      leading: Icon(r['source'] == 'mobile' ? Icons.my_location : Icons.access_time, color: MasarColors.primary),
      title: Text(r['date'].toString()),
      subtitle: Text('حضور $inTime  •  انصراف $outTime${(r['late_minutes'] ?? 0) > 0 ? '  •  تأخير ${r['late_minutes']} د' : ''}'),
      trailing: StatusChip(r['status']?.toString() ?? ''),
    ),
  );
}

Widget leaveTile(Map r) => Card(
  child: ListTile(
    leading: const Icon(Icons.event_note_outlined, color: MasarColors.purple),
    title: Text(r['type']?.toString() ?? 'إجازة'),
    subtitle: Text('${r['start_date']} → ${r['end_date']}  •  ${r['days']} يوم'),
    trailing: StatusChip(r['status']?.toString() ?? ''),
  ),
);

class MyList extends StatefulWidget {
  final ApiClient api;
  final String path, empty;
  final Widget Function(Map) builder;
  final VoidCallback onExpired;
  const MyList({super.key, required this.api, required this.path, required this.builder, required this.onExpired, required this.empty});
  @override
  State<MyList> createState() => MyListState();
}

class MyListState extends State<MyList> {
  List rows = [];
  bool loading = true;
  String? error;
  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    setState(() {
      loading = true;
      error = null;
    });
    try {
      final d = await widget.api.request('GET', widget.path);
      if (mounted) setState(() => rows = d['data'] as List);
    } catch (e) {
      if (e is ApiException && (e.status == 401 || e.status == 419)) {
        widget.onExpired();
      } else if (mounted) {
        setState(() => error = formatError(e));
      }
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  @override
  Widget build(BuildContext context) => RefreshIndicator(
    onRefresh: load,
    child: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (loading) const LinearProgressIndicator(),
        if (error != null) _Err(error!, load),
        if (!loading && error == null && rows.isEmpty)
          Padding(padding: const EdgeInsets.all(32), child: Center(child: Text(widget.empty, textAlign: TextAlign.center, style: const TextStyle(color: MasarColors.muted)))),
        ...rows.map((r) => widget.builder(Map.from(r as Map))),
      ],
    ),
  );
}

class _Err extends StatelessWidget {
  final String message;
  final VoidCallback retry;
  const _Err(this.message, this.retry);
  @override
  Widget build(BuildContext context) => Container(
    margin: const EdgeInsets.only(bottom: 12),
    padding: const EdgeInsets.all(12),
    decoration: BoxDecoration(color: const Color(0xFFFEF2F2), border: Border.all(color: MasarColors.red), borderRadius: BorderRadius.circular(12)),
    child: Row(children: [
      Expanded(child: Text(message, style: const TextStyle(color: MasarColors.red))),
      TextButton(onPressed: retry, child: const Text('إعادة')),
    ]),
  );
}

class PunchHome extends StatefulWidget {
  final ApiClient api;
  final LocationProvider locate;
  final VoidCallback onExpired;
  const PunchHome({super.key, required this.api, required this.locate, required this.onExpired});
  @override
  State<PunchHome> createState() => _PunchHomeState();
}

class _PunchHomeState extends State<PunchHome> {
  Map<String, dynamic>? me;
  bool loading = true, busy = false;
  String? error, notice;

  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    setState(() {
      loading = true;
      error = null;
    });
    try {
      final d = await widget.api.request('GET', 'me');
      if (mounted) setState(() => me = Map<String, dynamic>.from(d['data'] as Map));
    } catch (e) {
      if (e is ApiException && (e.status == 401 || e.status == 419)) {
        widget.onExpired();
      } else if (mounted) {
        setState(() => error = formatError(e));
      }
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  Future<void> punch(String dir) async {
    if (busy) return;
    setState(() {
      busy = true;
      error = null;
      notice = null;
    });
    try {
      final fix = await widget.locate();
      if (fix.mocked) {
        throw const ApiException(0, 'تم رصد موقع وهمي على الجهاز. أوقف تطبيقات تغيير الموقع ثم حاول مرة أخرى.');
      }
      final r = await widget.api.request('POST', 'me/punch', body: {
        'direction': dir,
        'latitude': fix.lat,
        'longitude': fix.lng,
        'accuracy': fix.accuracy,
        'mocked': fix.mocked,
      });
      final dist = r['distance_m'];
      if (mounted) {
        setState(() => notice = '${r['message']}${dist != null ? ' (على بعد $dist متر من موقع العمل)' : ''}');
      }
      await load();
    } catch (e) {
      if (e is ApiException && (e.status == 401 || e.status == 419)) {
        widget.onExpired();
      } else if (mounted) {
        setState(() => error = formatError(e));
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final emp = me?['employee'] as Map?;
    final today = me?['today'] as Map?;
    final geo = me?['geofence'] as Map?;
    final hasIn = today?['check_in'] != null, hasOut = today?['check_out'] != null;
    return RefreshIndicator(
      onRefresh: load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Container(
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(
              gradient: const LinearGradient(colors: [MasarColors.primary, MasarColors.blue]),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('أهلًا ${emp?['name'] ?? ''}', style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 22)),
              const SizedBox(height: 6),
              Text('${me?['date'] ?? ''}  •  ${emp?['job'] ?? ''}', style: const TextStyle(color: Colors.white70)),
              if (emp != null) Text('الدوام ${emp['shift_start']} - ${emp['shift_end']}', style: const TextStyle(color: Colors.white70)),
            ]),
          ),
          const SizedBox(height: 16),
          if (loading) const LinearProgressIndicator(),
          if (error != null) _Err(error!, () => setState(() => error = null)),
          if (notice != null)
            Container(
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(color: MasarColors.green.withValues(alpha: .1), border: Border.all(color: MasarColors.green), borderRadius: BorderRadius.circular(12)),
              child: Text(notice!, style: const TextStyle(color: Color(0xFF0B7A45), fontWeight: FontWeight.w700)),
            ),
          Row(children: [
            Expanded(child: StatCard(title: 'حضور اليوم', value: today?['check_in']?.toString() ?? '--', icon: Icons.login, color: MasarColors.green)),
            const SizedBox(width: 10),
            Expanded(child: StatCard(title: 'انصراف اليوم', value: today?['check_out']?.toString() ?? '--', icon: Icons.logout, color: MasarColors.orange)),
          ]),
          const SizedBox(height: 16),
          SizedBox(
            height: 56,
            child: FilledButton.icon(
              key: const Key('punch-in'),
              onPressed: busy || me == null || hasIn ? null : () => punch('in'),
              icon: busy ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.my_location),
              label: const Text('تسجيل حضور'),
            ),
          ),
          const SizedBox(height: 10),
          SizedBox(
            height: 56,
            child: OutlinedButton.icon(
              key: const Key('punch-out'),
              onPressed: busy || me == null || !hasIn || hasOut ? null : () => punch('out'),
              icon: const Icon(Icons.exit_to_app),
              label: const Text('تسجيل انصراف'),
            ),
          ),
          const SizedBox(height: 12),
          Text(
            geo == null || geo['configured'] != true
                ? 'يُسجَّل موقعك مع كل حركة حضور. لم تحدد الشركة نطاق عمل بعد.'
                : geo['required'] == true
                ? 'يجب أن تكون داخل نطاق موقع العمل (${geo['radius_m']} متر) لتسجيل الحضور والانصراف.'
                : 'يُسجَّل موقعك مع كل حركة. نطاق العمل المحدد ${geo['radius_m']} متر.',
            style: const TextStyle(color: MasarColors.muted, fontSize: 12),
          ),
          const SizedBox(height: 4),
          const Text('لا يطلب التطبيق إذن الموقع إلا عند الضغط على تسجيل الحضور أو الانصراف.', style: TextStyle(color: MasarColors.muted, fontSize: 12)),
        ],
      ),
    );
  }
}

class MyRequests extends StatefulWidget {
  final ApiClient api;
  final VoidCallback onExpired;
  const MyRequests({super.key, required this.api, required this.onExpired});
  @override
  State<MyRequests> createState() => _MyRequestsState();
}

class _MyRequestsState extends State<MyRequests> {
  int version = 0;
  Future<void> add() async {
    final ok = await Navigator.push<bool>(
      context,
      MaterialPageRoute(builder: (_) => Scaffold(appBar: AppBar(title: const Text('طلب جديد')), body: RecordForm(module: 'requests', title: 'طلب جديد', api: widget.api, endpoint: 'me/requests', self: true))),
    );
    if (ok == true && mounted) setState(() => version++);
  }

  @override
  Widget build(BuildContext context) => Stack(children: [
    MyList(key: ValueKey(version), api: widget.api, path: 'me/requests', onExpired: widget.onExpired, empty: 'لا توجد طلبات بعد', builder: (r) => Card(
      child: ListTile(
        leading: const Icon(Icons.assignment_outlined, color: MasarColors.primary),
        title: Text(r['title']?.toString() ?? ''),
        subtitle: Text('${r['type'] ?? ''}${r['value'] != null && r['value'].toString().isNotEmpty ? '  •  ${r['value']}' : ''}${r['rejection_reason'] != null ? '\nسبب الرفض: ${r['rejection_reason']}' : ''}'),
        trailing: StatusChip(r['status']?.toString() ?? ''),
      ),
    )),
    Positioned(left: 16, bottom: 16, child: FloatingActionButton.extended(key: const Key('new-request'), onPressed: add, icon: const Icon(Icons.add), label: const Text('طلب جديد'))),
  ]);
}

class Payslips extends StatelessWidget {
  final ApiClient api;
  final VoidCallback onExpired;
  const Payslips({super.key, required this.api, required this.onExpired});

  Future<void> pdf(BuildContext context, Map r) async {
    try {
      final res = await api.request('GET', 'me/payslips/${r['id']}/pdf', binary: true);
      await SharePlus.instance.share(ShareParams(
        files: [XFile.fromData(res['bytes'] as Uint8List, mimeType: res['mime'] as String, name: 'payslip-${r['month']}.pdf')],
        fileNameOverrides: ['payslip-${r['month']}.pdf'],
      ));
    } catch (e) {
      if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(formatError(e))));
    }
  }

  @override
  Widget build(BuildContext context) => MyList(
    api: api,
    path: 'me/payslips',
    onExpired: onExpired,
    empty: 'لا توجد مسيرات رواتب معتمدة بعد',
    builder: (r) => Card(
      child: ListTile(
        leading: const Icon(Icons.receipt_long, color: MasarColors.green),
        title: Text('راتب شهر ${r['month']}'),
        subtitle: Text('الصافي ${r['net_salary']}  •  الأساسي ${r['basic_salary']}  •  الخصومات ${r['deductions']}'),
        trailing: Builder(builder: (c) => IconButton(tooltip: 'مشاركة PDF', icon: const Icon(Icons.picture_as_pdf_outlined), onPressed: () => pdf(c, r))),
      ),
    ),
  );
}

/// HR/owner: set the company work location and radius used for GPS attendance.
class GeofencePage extends StatefulWidget {
  final ApiClient api;
  final LocationProvider locate;
  const GeofencePage({super.key, required this.api, this.locate = deviceLocation});
  @override
  State<GeofencePage> createState() => _GeofencePageState();
}

class _GeofencePageState extends State<GeofencePage> {
  final lat = TextEditingController(), lng = TextEditingController(), radius = TextEditingController(text: '150');
  bool required = false, loading = true, saving = false;
  String? error, notice;
  @override
  void initState() {
    super.initState();
    load();
  }

  @override
  void dispose() {
    lat.dispose();
    lng.dispose();
    radius.dispose();
    super.dispose();
  }

  Future<void> load() async {
    try {
      final d = Map<String, dynamic>.from((await widget.api.request('GET', 'settings/geofence'))['data'] as Map);
      if (mounted) {
        setState(() {
          lat.text = d['lat']?.toString() ?? '';
          lng.text = d['lng']?.toString() ?? '';
          radius.text = d['radius_m']?.toString() ?? '150';
          required = d['required'] == true;
        });
      }
    } catch (e) {
      if (mounted) setState(() => error = formatError(e));
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  Future<void> useHere() async {
    try {
      final f = await widget.locate();
      setState(() {
        lat.text = f.lat.toStringAsFixed(6);
        lng.text = f.lng.toStringAsFixed(6);
        error = null;
      });
    } catch (e) {
      setState(() => error = formatError(e));
    }
  }

  Future<void> save() async {
    setState(() {
      saving = true;
      error = null;
      notice = null;
    });
    try {
      await widget.api.request('PUT', 'settings/geofence', body: {
        'lat': lat.text.trim(),
        'lng': lng.text.trim(),
        'radius_m': int.tryParse(radius.text.trim()) ?? 150,
        'required': required ? 1 : 0,
      });
      if (mounted) setState(() => notice = 'تم حفظ نطاق موقع العمل.');
    } catch (e) {
      if (mounted) setState(() => error = formatError(e));
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => ListView(
    padding: const EdgeInsets.all(16),
    children: [
      const PageHeading('موقع العمل للحضور', subtitle: 'يستخدمه الموظفون عند تسجيل الحضور من التطبيق'),
      if (loading) const LinearProgressIndicator(),
      if (error != null) _Err(error!, () => setState(() => error = null)),
      if (notice != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: Text(notice!, style: const TextStyle(color: Color(0xFF0B7A45), fontWeight: FontWeight.w700))),
      OutlinedButton.icon(key: const Key('use-here'), onPressed: useHere, icon: const Icon(Icons.my_location), label: const Text('استخدم موقعي الحالي')),
      const SizedBox(height: 12),
      TextField(controller: lat, keyboardType: const TextInputType.numberWithOptions(decimal: true, signed: true), decoration: const InputDecoration(labelText: 'خط العرض')),
      const SizedBox(height: 12),
      TextField(controller: lng, keyboardType: const TextInputType.numberWithOptions(decimal: true, signed: true), decoration: const InputDecoration(labelText: 'خط الطول')),
      const SizedBox(height: 12),
      TextField(controller: radius, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'النطاق بالمتر (25 إلى 5000)')),
      SwitchListTile(contentPadding: EdgeInsets.zero, title: const Text('إلزام الحضور داخل النطاق'), subtitle: const Text('عند التعطيل يُسجَّل الموقع دون رفض الحركة'), value: required, onChanged: (v) => setState(() => required = v)),
      const SizedBox(height: 8),
      FilledButton(onPressed: saving ? null : save, child: Text(saving ? 'جارٍ الحفظ...' : 'حفظ')),
    ],
  );
}
