import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/api_client.dart';
import '../../core/auth.dart';

/// Operational Team -> Incoming Submissions. Same API as the web screen (`/operations/submissions`):
/// the server limits every list, filter option and detail to the signed-in user's own verticals.

class OpsOption {
  const OpsOption(this.key, this.label);

  final String key;
  final String label;

  static List<OpsOption> listFrom(Object? raw) => [
        for (final o in (raw as List?) ?? const [])
          if (o is Map) OpsOption('${o['key'] ?? o['id']}', '${o['label'] ?? o['name']}'),
      ];
}

class OpsFilterOptions {
  const OpsFilterOptions({this.statuses = const [], this.verticals = const [], this.printTypes = const [], this.designers = const []});

  final List<OpsOption> statuses;
  final List<OpsOption> verticals;
  final List<OpsOption> printTypes;
  final List<OpsOption> designers;

  factory OpsFilterOptions.fromJson(Map<String, dynamic> j) => OpsFilterOptions(
        statuses: OpsOption.listFrom(j['statuses']),
        verticals: OpsOption.listFrom(j['verticals']),
        printTypes: OpsOption.listFrom(j['print_types']),
        designers: OpsOption.listFrom(j['designers']),
      );
}

/// The filters in use. Empty strings mean "all"; dates are `yyyy-MM-dd`.
@immutable
class OpsFilters {
  const OpsFilters({this.status = '', this.zoho = '', this.vertical = '', this.printType = '', this.designer = '', this.dateFrom = '', this.dateTo = '', this.search = ''});

  final String status, zoho, vertical, printType, designer, dateFrom, dateTo, search;

  OpsFilters copyWith({String? status, String? zoho, String? vertical, String? printType, String? designer, String? dateFrom, String? dateTo, String? search}) => OpsFilters(
        status: status ?? this.status,
        zoho: zoho ?? this.zoho,
        vertical: vertical ?? this.vertical,
        printType: printType ?? this.printType,
        designer: designer ?? this.designer,
        dateFrom: dateFrom ?? this.dateFrom,
        dateTo: dateTo ?? this.dateTo,
        search: search ?? this.search,
      );

  /// Filters set in the panel (the search box is counted separately).
  int get activeCount => [status, zoho, vertical, printType, designer, dateFrom.isNotEmpty || dateTo.isNotEmpty ? 'd' : ''].where((v) => v.isNotEmpty).length;

  bool get isEmpty => activeCount == 0 && search.trim().isEmpty;

  Map<String, dynamic> toQuery() => {
        if (status.isNotEmpty) 'status': status,
        if (zoho.trim().isNotEmpty) 'zoho': zoho.trim(),
        if (vertical.isNotEmpty) 'vertical': vertical,
        if (printType.isNotEmpty) 'print_type': printType,
        if (designer.isNotEmpty) 'designer': designer,
        if (dateFrom.isNotEmpty) 'date_from': dateFrom,
        if (dateTo.isNotEmpty) 'date_to': dateTo,
        if (search.trim().isNotEmpty) 'search': search.trim(),
      };

  @override
  bool operator ==(Object other) => other is OpsFilters && _key == other._key;

  @override
  int get hashCode => _key.hashCode;

  String get _key => [status, zoho, vertical, printType, designer, dateFrom, dateTo, search].join('|');
}

class OpsSubmission {
  OpsSubmission({
    required this.id,
    required this.printJobId,
    required this.taskName,
    required this.verticalLabel,
    required this.status,
    required this.statusLabel,
    required this.statusTone,
    this.zoho,
    this.client,
    this.designer,
    this.printTypeLabel,
    this.materialAndArea,
    this.material,
    this.sqFt,
    this.deliveryLabel,
  });

  final int id;
  final String printJobId, taskName, verticalLabel, status, statusLabel, statusTone;
  final String? zoho, client, designer, printTypeLabel, materialAndArea, material, deliveryLabel;
  final double? sqFt;

  factory OpsSubmission.fromJson(Map<String, dynamic> j) => OpsSubmission(
        id: (j['id'] as num).toInt(),
        printJobId: '${j['print_job_id'] ?? ''}',
        taskName: '${j['task_name'] ?? ''}',
        verticalLabel: '${j['vertical_label'] ?? ''}',
        status: '${j['status'] ?? ''}',
        statusLabel: '${j['status_label'] ?? ''}',
        statusTone: '${j['status_tone'] ?? 'grey'}',
        zoho: _text(j['zoho_project_number']),
        client: _text(j['client']),
        designer: _text((j['designer'] as Map?)?['name']),
        printTypeLabel: _text(j['print_type_label']),
        materialAndArea: _text(j['material_and_area']),
        material: _text(j['material']),
        sqFt: (j['sq_ft'] as num?)?.toDouble(),
        deliveryLabel: _text(j['requested_delivery_label']),
      );
}

class OpsFile {
  const OpsFile(this.name, this.url, this.size);

  final String name, url;
  final int? size;
}

class OpsSubmissionDetail {
  OpsSubmissionDetail({required this.summary, this.teamLabel, this.totalCreatives, this.submittedLabel, this.links = const [], this.files = const []});

  final OpsSubmission summary;
  final String? teamLabel, submittedLabel;
  final int? totalCreatives;
  final List<String> links;
  final List<OpsFile> files;

  factory OpsSubmissionDetail.fromJson(Map<String, dynamic> j) => OpsSubmissionDetail(
        summary: OpsSubmission.fromJson(j),
        teamLabel: _text(j['operations_team_label']),
        totalCreatives: (j['total_creatives'] as num?)?.toInt(),
        submittedLabel: _text(j['submitted_label']),
        links: [for (final l in (j['wetransfer_links'] as List?) ?? const []) '$l'],
        files: [
          for (final f in (j['files'] as List?) ?? const [])
            if (f is Map) OpsFile('${f['name']}', '${f['url']}', (f['size'] as num?)?.toInt()),
        ],
      );
}

String? _text(Object? v) => v == null || '$v'.trim().isEmpty ? null : '$v';

/// Badge colours, matching the web (blue / orange / red / green).
({Color bg, Color fg}) opsTone(String tone) => switch (tone) {
      'blue' => (bg: const Color(0xFFE8F0FE), fg: const Color(0xFF1A56DB)),
      'orange' => (bg: const Color(0xFFFFF4E0), fg: const Color(0xFFB45309)),
      'red' => (bg: const Color(0xFFFDECEC), fg: const Color(0xFFC62828)),
      'green' => (bg: const Color(0xFFE8F5E9), fg: const Color(0xFF2E7D32)),
      _ => (bg: const Color(0xFFF0F0F0), fg: const Color(0xFF555555)),
    };

class OperationsApi {
  OperationsApi(this._api);

  final ApiClient _api;

  static const perPage = 10;

  Future<({List<OpsSubmission> items, int total, int page, int lastPage})> list(OpsFilters filters, {int page = 1}) async {
    final json = await _api.get('/operations/submissions', query: {...filters.toQuery(), 'page': page, 'per_page': perPage});
    final meta = (json['meta'] as Map?) ?? const {};
    return (
      items: [for (final r in (json['data'] as List?) ?? const []) OpsSubmission.fromJson(r as Map<String, dynamic>)],
      total: (meta['total'] as num?)?.toInt() ?? 0,
      page: (meta['current_page'] as num?)?.toInt() ?? page,
      lastPage: (meta['last_page'] as num?)?.toInt() ?? 1,
    );
  }

  Future<OpsFilterOptions> filterOptions() async => OpsFilterOptions.fromJson(await _api.get('/operations/submissions/filters'));

  Future<OpsSubmissionDetail> detail(String printJobId) async {
    final json = await _api.get('/operations/submissions/${Uri.encodeComponent(printJobId)}');
    return OpsSubmissionDetail.fromJson((json['data'] as Map).cast<String, dynamic>());
  }
}

final operationsApiProvider = Provider<OperationsApi>((ref) => OperationsApi(ref.watch(apiClientProvider)));

final opsFiltersProvider = NotifierProvider<OpsFiltersController, OpsFilters>(OpsFiltersController.new);

class OpsFiltersController extends Notifier<OpsFilters> {
  @override
  OpsFilters build() => const OpsFilters();

  void set(OpsFilters filters) => state = filters;

  void search(String term) => state = state.copyWith(search: term);

  void clear() => state = const OpsFilters();
}

final opsFilterOptionsProvider = FutureProvider.autoDispose<OpsFilterOptions>((ref) => ref.watch(operationsApiProvider).filterOptions());

final opsDetailProvider = FutureProvider.autoDispose.family<OpsSubmissionDetail, String>((ref, id) => ref.watch(operationsApiProvider).detail(id));

class OpsListState {
  const OpsListState({this.items = const [], this.total = 0, this.page = 0, this.lastPage = 1, this.loadingMore = false, this.loadMoreError});

  final List<OpsSubmission> items;
  final int total, page, lastPage;
  final bool loadingMore;
  final String? loadMoreError;

  bool get hasMore => page < lastPage;

  OpsListState copyWith({List<OpsSubmission>? items, int? total, int? page, int? lastPage, bool? loadingMore, String? loadMoreError}) => OpsListState(
        items: items ?? this.items,
        total: total ?? this.total,
        page: page ?? this.page,
        lastPage: lastPage ?? this.lastPage,
        loadingMore: loadingMore ?? this.loadingMore,
        loadMoreError: loadMoreError,
      );
}

/// The list for the current filters: page 1 on build (and whenever the filters change), more pages on [loadMore].
final opsListProvider = AsyncNotifierProvider.autoDispose<OpsListController, OpsListState>(OpsListController.new);

class OpsListController extends AsyncNotifier<OpsListState> {
  @override
  Future<OpsListState> build() async {
    final r = await ref.watch(operationsApiProvider).list(ref.watch(opsFiltersProvider));
    return OpsListState(items: r.items, total: r.total, page: r.page, lastPage: r.lastPage);
  }

  Future<void> loadMore() async {
    final current = state.value;
    if (current == null || current.loadingMore || !current.hasMore) return;

    final filters = ref.read(opsFiltersProvider);
    state = AsyncData(current.copyWith(loadingMore: true));
    try {
      final r = await ref.read(operationsApiProvider).list(filters, page: current.page + 1);
      if (filters != ref.read(opsFiltersProvider)) return; // the filters changed meanwhile; build() has reloaded
      final seen = {for (final s in current.items) s.id};
      state = AsyncData(current.copyWith(items: [...current.items, ...r.items.where((s) => !seen.contains(s.id))], total: r.total, page: r.page, lastPage: r.lastPage, loadingMore: false));
    } on ApiException catch (e) {
      state = AsyncData(current.copyWith(loadingMore: false, loadMoreError: e.message));
    }
  }
}
