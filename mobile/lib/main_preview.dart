import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:http/http.dart' as http;
import 'core/api.dart';
import 'core/theme.dart';
import 'features/shell.dart';

// Separate offline preview entrypoint. Production main.dart and authentication are unchanged.
void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const OfflinePreview());
}

final previewPermissions =
    [
          'dashboard',
          'employees',
          'attendance',
          'leaves',
          'payroll',
          'documents',
          'penalties',
          'requests',
          'reports',
        ]
        .expand(
          (m) => [
            'view',
            'create',
            'edit',
            'delete',
            'approve',
            'upload',
            'export',
            'export_excel',
            'lock',
          ].map((a) => '$m.$a'),
        )
        .toList();

class OfflinePreview extends StatefulWidget {
  const OfflinePreview({super.key});
  @override
  State<OfflinePreview> createState() => _OfflinePreviewState();
}

class _OfflinePreviewState extends State<OfflinePreview> {
  final api = ApiClient(
    'https://offline-preview.invalid',
    client: PreviewTransport(),
    persistSession: false,
  );
  @override
  void dispose() {
    api.close();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
    debugShowCheckedModeBanner: false,
    theme: MasarTheme.light,
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar'), Locale('en')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    builder: (context, child) => Directionality(
      textDirection: TextDirection.rtl,
      child: Column(
        children: [
          Material(
            color: Colors.amber.shade100,
            child: SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.all(8),
                child: Text(
                  'معاينة دون إنترنت • بيانات توضيحية فقط • لا تغييرات على السيرفر',
                  textAlign: TextAlign.center,
                  style: TextStyle(fontSize: 12, color: Colors.brown.shade900),
                ),
              ),
            ),
          ),
          Expanded(child: child!),
        ],
      ),
    ),
    home: AppShell(
      api: api,
      session: {
        'user': const {
          'id': 1,
          'name': 'مدير المعاينة',
          'role': 'company_manager',
        },
        'permissions': previewPermissions,
      },
      onLogout: () async {},
      onExpired: () {},
    ),
  );
}

List<Map<String, dynamic>> sampleRows(String p) {
  Map<String, dynamic> r(int id, String title, String sub, String status, Map<String, dynamic> fields) =>
      {'id': id, 'title': title, 'subtitle': sub, 'status': status, 'fields': fields, 'edit': {'employee_id': 101}};
  switch (p) {
    case 'attendance':
      return [
        r(1, 'أحمد حسن', '28/11/2026', 'Present', {'الحضور': '08:57', 'الانصراف': '17:04', 'ساعات العمل': '8.1', 'التأخير': '0 دقيقة', 'المصدر': 'تطبيق الموبايل (GPS)'}),
        r(2, 'مريم عادل', '28/11/2026', 'Late', {'الحضور': '09:18', 'الانصراف': 'غير مسجل', 'التأخير': '18 دقيقة', 'المصدر': 'إدخال إداري'}),
        r(3, 'محمود سمير', '28/11/2026', 'Absent', {'الحالة': 'غياب بدون إذن'}),
      ];
    case 'leaves':
      return [
        r(1, 'أحمد حسن', 'اعتيادية', 'Approved', {'من': '02/12/2026', 'إلى': '03/12/2026', 'الأيام': '2', 'السبب': 'ظروف عائلية'}),
        r(2, 'مريم عادل', 'مرضية', 'Pending', {'من': '29/11/2026', 'إلى': '30/11/2026', 'الأيام': '2', 'السبب': 'إجازة مرضية بتقرير'}),
      ];
    case 'penalties':
      return [r(1, 'محمود سمير', 'خصم تأخير', 'Approved', {'التاريخ': '20/11/2026', 'الخصم': '150', 'السبب': 'تأخير متكرر'})];
    case 'requests':
      return [
        r(1, 'سلفة على الراتب', 'أحمد حسن • سلفة', 'Pending', {'القيمة': '2000', 'تاريخ الطلب': '27/11/2026', 'التفاصيل': 'سلفة لمصاريف دراسة'}),
        r(2, 'عمل إضافي الخميس', 'مريم عادل • إضافي', 'Approved', {'من': '17:00', 'إلى': '20:00', 'الفترة': 'نهاري'}),
        r(3, 'مكافأة أداء', 'محمود سمير • مكافأة', 'Rejected', {'القيمة': '500', 'سبب الرفض': 'خارج الميزانية'}),
      ];
    default:
      return [r(1, 'عنصر توضيحي', 'بيانات معاينة', 'Approved', {'ملاحظة': 'بيانات توضيحية فقط'})];
  }
}

class PreviewTransport extends http.BaseClient {
  int sequence = 103;
  final List<Map<String, dynamic>> employees = [
    {
      'id': 101,
      'title': 'أحمد حسن ',
      'subtitle': '101 • محاسب • المالية',
      'status': 'Active',
      'fields': {
        'كود الموظف': '101',
        'القسم': 'المالية',
        'الوظيفة': 'محاسب',
        'تاريخ بداية العقد': '01/01/2025',
        'الإجمالي المتفق عليه': '20000',
      },
      'edit': {
        'full_name': 'أحمد حسن ',
        'employee_code': '101',
        'department_id': 1,
        'job_id': 1,
        'contract_start_date': '01/01/2025',
      },
    },
    {
      'id': 102,
      'title': 'مريم عادل ',
      'subtitle': '102 • الموارد البشرية',
      'status': 'Active',
      'fields': {'كود الموظف': '102', 'القسم': 'الموارد البشرية'},
      'edit': {'full_name': 'مريم عادل ', 'employee_code': '102'},
    },
  ];
  final Map<String, List<Map<String, dynamic>>> added = {};
  Map<String, dynamic>? meToday;
  Map<String, dynamic> page(List<dynamic> rows) => {
    'data': rows,
    'current_page': 1,
    'last_page': 1,
    'total': rows.length,
  };
  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) async {
    // Never creates a network client or forwards any request. Edits live in memory only.
    final p = request.url.path.replaceFirst('/mobile/v1/', '');
    dynamic data;
    int status = 200;
    Map<String, dynamic> body = {};
    if (request is http.Request && request.body.isNotEmpty) {
      try {
        body = Map<String, dynamic>.from(jsonDecode(request.body) as Map);
      } catch (_) {}
    }
    if (request.method == 'POST' && p == 'me/punch') {
      final dir = body['direction'];
      meToday = {
        ...?meToday,
        'date': '2026-11-28',
        if (dir == 'in') 'check_in': '08:57',
        if (dir == 'out') 'check_out': '17:04',
        'source': 'mobile',
      };
      data = {
        'success': true,
        'message': dir == 'in' ? 'تم تسجيل حضورك.' : 'تم تسجيل انصرافك.',
        'distance_m': 38,
        'today': meToday,
      };
    } else if (request.method == 'PUT' && p == 'settings/geofence') {
      data = {'success': true, 'data': {}};
    } else if (request.method != 'GET') {
      if (p.startsWith('payroll') ||
          p.contains('/export') ||
          request is http.MultipartRequest) {
        status = 422;
        data = {
          'message':
              'هذه معاينة محلية. الحسابات النهائية ورفع الملفات والتصدير تحتاج النسخة المتصلة؛ لم يتم إرسال أي شيء.',
        };
      } else if (p == 'employees' && request.method == 'POST') {
        employees.insert(0, {
          'id': sequence++,
          'title': body['full_name'] ?? 'موظف توضيحي',
          'subtitle': 'أضيف محليًا فقط',
          'status': 'معاينة',
          'fields': {
            'الاسم': body['full_name'],
            'تاريخ بداية العقد': body['contract_start_date'],
          },
          'edit': body,
        });
        data = {'success': true, 'message': 'حُفظ في ذاكرة المعاينة فقط'};
      } else if (p.startsWith('employees/') && request.method == 'PUT') {
        final id = int.tryParse(p.split('/')[1]);
        final row = employees.where((e) => e['id'] == id).firstOrNull;
        if (row != null) {
          row['title'] = body['full_name'] ?? row['title'];
          row['edit'] = body;
          row['fields'] = {'الاسم': row['title'], 'الهاتف': body['phone']};
        }
        data = {'success': true};
      } else {
        added.putIfAbsent(p, () => []).add({
          'id': sequence++,
          'title': body['title'] ?? 'حركة توضيحية محلية',
          'subtitle': 'تجربة دون إنترنت',
          'status': 'معاينة',
          'fields': body,
          'edit': body,
        });
        data = {
          'success': true,
          'message': 'التجربة محلية فقط ولا تغيّر أي بيانات حقيقية',
        };
      }
    } else if (p == 'me') {
      data = {
        'data': {
          'employee': {'id': 101, 'name': 'أحمد حسن', 'code': '101', 'job': 'محاسب', 'department': 'المالية', 'shift_start': '09:00', 'shift_end': '17:00'},
          'today': meToday,
          'geofence': {'configured': true, 'required': true, 'lat': 30.0444, 'lng': 31.2357, 'radius_m': 150},
          'date': '2026-11-28',
        },
      };
    } else if (p == 'me/attendance') {
      data = page([
        {'id': 1, 'date': '2026-11-27', 'check_in': '08:55', 'check_out': '17:02', 'status': 'Present', 'late_minutes': 0, 'source': 'mobile'},
        {'id': 2, 'date': '2026-11-26', 'check_in': '09:18', 'check_out': '17:00', 'status': 'Late', 'late_minutes': 18, 'source': 'manual'},
      ]);
    } else if (p == 'me/leaves') {
      data = page([
        {'id': 1, 'type': 'اعتيادية', 'start_date': '2026-12-02', 'end_date': '2026-12-03', 'days': 2, 'status': 'Approved'},
      ]);
    } else if (p == 'me/requests') {
      data = page([
        {'id': 1, 'title': 'سلفة على الراتب', 'type': 'سلفة', 'status': 'Pending', 'value': '2000'},
        {'id': 2, 'title': 'عمل إضافي الخميس', 'type': 'إضافي', 'status': 'Approved'},
      ]);
    } else if (p == 'me/request-types') {
      data = {
        'request_types': [
          {'id': 1, 'name': 'سلفة', 'source': 'advance'},
          {'id': 2, 'name': 'إضافي', 'source': 'overtime'},
          {'id': 4, 'name': 'طلب آخر', 'source': 'other'},
        ],
      };
    } else if (p == 'me/payslips') {
      data = page([
        {'id': 1, 'month': '2026-10', 'status': 'Paid', 'basic_salary': '15000', 'deductions': '350', 'net_salary': '19650'},
      ]);
    } else if (p == 'settings/geofence') {
      data = {'data': {'configured': true, 'required': true, 'lat': 30.0444, 'lng': 31.2357, 'radius_m': 150}};
    } else if (p == 'dashboard') {
      data = {
        'date': '2026-11-28',
        'metrics': [
          {'key': 'employees', 'label': 'الموظفون النشطون', 'value': employees.length + 38, 'hint': 'على رأس العمل'},
          {'key': 'present', 'label': 'الحاضرون اليوم', 'value': 35, 'hint': 'من 40 مجدولين'},
          {'key': 'late', 'label': 'متأخرون اليوم', 'value': 4, 'hint': 'بعد السماح'},
          {'key': 'leave', 'label': 'في إجازة', 'value': 2, 'hint': 'إجازات معتمدة'},
          {'key': 'requests', 'label': 'طلبات معلقة', 'value': 3, 'hint': 'تنتظر المراجعة'},
          {'key': 'docs', 'label': 'مستندات تنتهي قريبًا', 'value': 5, 'hint': 'خلال 30 يومًا'},
        ],
        'attention': [
          {'key': 'requests', 'title': 'طلبات تنتظر المراجعة', 'count': 3, 'description': 'سلف وإضافي وطلبات أخرى'},
          {'key': 'documents', 'title': 'مستندات تنتهي قريبًا', 'count': 5, 'description': 'راجع تواريخ الانتهاء'},
        ],
      };
    } else if (p == 'lookups') {
      data = {
        'departments': [
          {'id': 1, 'name': 'المالية'},
          {'id': 2, 'name': 'الموارد البشرية'},
        ],
        'jobs': [
          {'id': 1, 'name': 'محاسب'},
        ],
        'branches': [
          {'id': 1, 'name': 'الرئيسي'},
        ],
        'statuses': [
          {'id': 1, 'name': 'نشط'},
        ],
        'leave_types': [
          {'id': 1, 'name': 'اعتيادية'},
        ],
        'penalty_types': [
          {'id': 1, 'name': 'لفت نظر'},
        ],
        'document_types': [
          {'id': 1, 'name': 'عقد عمل'},
        ],
        'request_types': [
          {'id': 1, 'name': 'سلفة', 'source': 'advance'},
          {'id': 2, 'name': 'إضافي', 'source': 'overtime'},
          {'id': 3, 'name': 'مكافأة', 'source': 'bonus'},
          {'id': 4, 'name': 'طلب آخر', 'source': 'other'},
        ],
      };
    } else if (p == 'people') {
      data = page(
        employees
            .map(
              (e) => {
                'id': e['id'],
                'full_name': e['title'],
                'employee_code': e['edit']['employee_code'],
              },
            )
            .toList(),
      );
    } else if (p == 'employees') {
      final search = request.url.queryParameters['search'] ?? '';
      data = page(
        employees.where((e) => e['title'].toString().contains(search)).toList(),
      );
    } else if (p.contains('/profile')) {
      final id = int.tryParse(p.split('/')[1]);
      data = {
        'data': employees.firstWhere(
          (e) => e['id'] == id,
          orElse: () => employees.first,
        ),
      };
    } else if (p.contains('/history')) {
      data = page([]);
    } else if (p == 'payroll') {
      data = {
        ...page([
          {
            'id': 1,
            'title': 'أحمد حسن ',
            'subtitle': 'نوفمبر 2026',
            'status': 'Draft',
            'fields': {
              'الأساسي': '15000',
              'البدلات': '5000',
              'الصافي التوضيحي': '18000',
            },
            'edit': {'bonus': 0},
          },
        ]),
        'summary': {
          'month': '2026-11',
          'employees': 1,
          'net': '18000',
          'cost': '22000',
        },
      };
    } else if (p == 'reports') {
      data = {
        ...page([
          {
            'id': 1,
            'title': 'ملخص الحضور الشهري',
            'subtitle': 'نوفمبر 2026',
            'fields': {'الموظفون': employees.length},
          },
        ]),
        'summary': {'employees': employees.length},
      };
    } else if (p == 'summary') {
      data = {
        ...page([]),
        'summary': {
          'month': '2026-11',
          'employees': employees.length,
          'present': 1,
          'absent': 1,
        },
      };
    } else if (p == 'notifications') {
      data = page([
        {
          'id': 1,
          'title': 'مرحبًا في نسخة المعاينة',
          'subtitle': 'التغييرات محلية وتختفي عند إغلاق التطبيق',
          'status': 'جديد',
          'fields': {},
        },
      ]);
    } else if (p == 'documents') {
      data = page([
        {
          'id': 1,
          'title': 'عقد عمل ',
          'subtitle': 'أحمد حسن',
          'status': 'مكتمل',
          'has_file': false,
          'fields': {
            'النوع': 'عقد عمل',
            'ملاحظة': 'لا يوجد ملف حقيقي في هذه المعاينة',
          },
        },
      ]);
    } else {
      data = page([...?added[p], ...sampleRows(p)]);
    }
    final bytes = utf8.encode(jsonEncode(data));
    return http.StreamedResponse(
      Stream.value(bytes),
      status,
      headers: {'content-type': 'application/json; charset=utf-8'},
    );
  }
}
