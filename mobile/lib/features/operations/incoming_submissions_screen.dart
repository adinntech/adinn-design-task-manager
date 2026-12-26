import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../core/api_client.dart';
import '../../core/theme.dart';
import 'submissions_data.dart';

/// Operational Team -> Incoming Submissions (Screen 02) for phones: search, compact filters, a card
/// per submission, pull-to-refresh and load-more. Only the user's verticals ever come back from the API.
class IncomingSubmissionsScreen extends ConsumerStatefulWidget {
  const IncomingSubmissionsScreen({super.key});

  @override
  ConsumerState<IncomingSubmissionsScreen> createState() => _IncomingSubmissionsScreenState();
}

class _IncomingSubmissionsScreenState extends ConsumerState<IncomingSubmissionsScreen> {
  final _search = TextEditingController();
  final _scroll = ScrollController();
  Timer? _debounce;

  @override
  void initState() {
    super.initState();
    _scroll.addListener(() {
      if (_scroll.position.pixels > _scroll.position.maxScrollExtent - 320) ref.read(opsListProvider.notifier).loadMore();
    });
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    _scroll.dispose();
    super.dispose();
  }

  void _onSearch(String value) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 400), () => ref.read(opsFiltersProvider.notifier).search(value));
  }

  void _clearAll() {
    _debounce?.cancel();
    _search.clear();
    ref.read(opsFiltersProvider.notifier).clear();
  }

  Future<void> _refresh() async {
    ref.invalidate(opsListProvider);
    ref.invalidate(opsFilterOptionsProvider);
    await ref.read(opsListProvider.future).catchError((_) => const OpsListState());
  }

  Future<void> _openFilters() async {
    final options = await ref.read(opsFilterOptionsProvider.future).catchError((_) => const OpsFilterOptions());
    if (!mounted) return;
    final picked = await showModalBottomSheet<OpsFilters>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      backgroundColor: Colors.white,
      builder: (_) => _FilterSheet(initial: ref.read(opsFiltersProvider), options: options),
    );
    if (picked != null) ref.read(opsFiltersProvider.notifier).set(picked.copyWith(search: _search.text));
  }

  @override
  Widget build(BuildContext context) {
    final filters = ref.watch(opsFiltersProvider);
    final list = ref.watch(opsListProvider);
    final active = filters.activeCount;

    return Scaffold(
      appBar: AppBar(
        title: const Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('Incoming Submissions'),
          Text('Printing submissions for your verticals', style: TextStyle(fontSize: 11, color: Colors.black54, fontWeight: FontWeight.w500)),
        ]),
      ),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(14, 8, 14, 0),
          child: TextField(
            key: const Key('ops-search'),
            controller: _search,
            onChanged: _onSearch,
            textInputAction: TextInputAction.search,
            onSubmitted: (v) {
              _debounce?.cancel();
              ref.read(opsFiltersProvider.notifier).search(v);
            },
            decoration: InputDecoration(
              hintText: 'Print Job ID, Zoho Project No. or Client',
              prefixIcon: const Icon(Icons.search_rounded),
              suffixIcon: _search.text.isEmpty
                  ? null
                  : IconButton(tooltip: 'Clear search', icon: const Icon(Icons.close_rounded), onPressed: () {
                      _search.clear();
                      _onSearch('');
                      setState(() {});
                    }),
              isDense: true,
              filled: true,
              fillColor: Colors.white,
              border: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Color(0xFFE5E5E5))),
              enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Color(0xFFE5E5E5))),
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(14, 10, 14, 4),
          child: Row(children: [
            OutlinedButton.icon(
              key: const Key('ops-filters'),
              onPressed: _openFilters,
              icon: const Icon(Icons.tune_rounded, size: 18),
              label: Text(active > 0 ? 'Filters ($active)' : 'Filters'),
              style: OutlinedButton.styleFrom(
                foregroundColor: active > 0 ? adinnRed : const Color(0xFF333333),
                side: BorderSide(color: active > 0 ? adinnRed : const Color(0xFFE5E5E5)),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
              ),
            ),
            const SizedBox(width: 8),
            if (!filters.isEmpty)
              TextButton.icon(
                key: const Key('ops-clear'),
                onPressed: _clearAll,
                icon: const Icon(Icons.refresh_rounded, size: 18),
                label: const Text('Clear Filters'),
                style: TextButton.styleFrom(foregroundColor: adinnRed),
              ),
            const Spacer(),
            list.maybeWhen(
              data: (s) => Text.rich(
                TextSpan(children: [
                  TextSpan(text: '${s.total}', style: const TextStyle(color: adinnRed, fontWeight: FontWeight.w800, fontSize: 16)),
                  TextSpan(text: s.total == 1 ? ' submission' : ' submissions'),
                ]),
                key: const Key('ops-count'),
              ),
              orElse: () => const SizedBox.shrink(),
            ),
          ]),
        ),
        Expanded(
          child: RefreshIndicator(
            color: adinnRed,
            onRefresh: _refresh,
            child: list.when(
              loading: () => ListView.builder(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.all(14), itemCount: 4, itemBuilder: (_, _) => const _SkeletonCard()),
              error: (e, _) => _Message(
                icon: Icons.cloud_off_rounded,
                title: 'Could not load submissions',
                body: e is ApiException ? e.message : 'Something went wrong. Please try again.',
                action: FilledButton(onPressed: () => ref.invalidate(opsListProvider), style: FilledButton.styleFrom(backgroundColor: adinnRed), child: const Text('Retry')),
              ),
              data: (s) {
                if (s.items.isEmpty) {
                  return _Message(
                    icon: filters.isEmpty ? Icons.inbox_outlined : Icons.search_off_rounded,
                    title: filters.isEmpty ? 'No incoming submissions yet' : 'No submissions match these filters',
                    body: filters.isEmpty
                        ? 'Tickets that Designers move to Operations in your verticals will appear here. If none of your verticals are set, ask an Admin.'
                        : 'Try a wider date range or another status.',
                    action: filters.isEmpty ? null : OutlinedButton(onPressed: _clearAll, child: const Text('Clear Filters')),
                  );
                }
                return ListView.builder(
                  key: const Key('ops-list'),
                  controller: _scroll,
                  physics: const AlwaysScrollableScrollPhysics(),
                  padding: const EdgeInsets.fromLTRB(14, 6, 14, 110),
                  itemCount: s.items.length + 1,
                  itemBuilder: (_, i) {
                    if (i < s.items.length) {
                      final item = s.items[i];
                      return _SubmissionCard(item: item, onTap: () => context.push('/operations/submission/${Uri.encodeComponent(item.printJobId)}'));
                    }
                    if (s.loadingMore) return const Padding(padding: EdgeInsets.all(18), child: Center(child: CircularProgressIndicator(strokeWidth: 2.4)));
                    if (s.loadMoreError != null) {
                      return Center(child: TextButton(onPressed: () => ref.read(opsListProvider.notifier).loadMore(), child: Text('${s.loadMoreError} Tap to retry.')));
                    }
                    return Padding(
                      padding: const EdgeInsets.all(16),
                      child: Center(child: Text(s.hasMore ? 'Scroll for more' : 'Showing all ${s.total}', style: const TextStyle(color: Colors.black45, fontSize: 12))),
                    );
                  },
                );
              },
            ),
          ),
        ),
      ]),
    );
  }
}

class _SubmissionCard extends StatelessWidget {
  const _SubmissionCard({required this.item, required this.onTap});

  final OpsSubmission item;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final tone = opsTone(item.statusTone);
    Widget row(IconData icon, String label, String? value) => Padding(
          padding: const EdgeInsets.only(top: 6),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Icon(icon, size: 15, color: Colors.black38),
            const SizedBox(width: 6),
            SizedBox(width: 92, child: Text(label, style: const TextStyle(fontSize: 12, color: Colors.black54))),
            Expanded(child: Text(value ?? '—', style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: Color(0xFF171717)))),
          ]),
        );

    return Card(
      key: ValueKey('ops-card-${item.id}'),
      margin: const EdgeInsets.only(bottom: 10),
      elevation: 0,
      color: Colors.white,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14), side: const BorderSide(color: Color(0xFFE5E5E5))),
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text(item.printJobId, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: Color(0xFF171717)))),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                decoration: BoxDecoration(color: tone.bg, borderRadius: BorderRadius.circular(99)),
                child: Text(item.statusLabel, style: TextStyle(color: tone.fg, fontSize: 11, fontWeight: FontWeight.w700)),
              ),
            ]),
            const SizedBox(height: 2),
            Text(item.taskName, style: const TextStyle(fontSize: 13, color: Color(0xFF333333))),
            const SizedBox(height: 4),
            row(Icons.tag_rounded, 'Zoho', item.zoho),
            row(Icons.business_rounded, 'Client', item.client),
            row(Icons.category_outlined, 'Vertical', item.verticalLabel),
            row(Icons.brush_outlined, 'Designer', item.designer),
            row(Icons.print_outlined, 'Print Type', item.printTypeLabel),
            row(Icons.straighten_rounded, 'Material', item.materialAndArea),
            row(Icons.event_rounded, 'Delivery', item.deliveryLabel),
            const SizedBox(height: 10),
            Align(
              alignment: Alignment.centerRight,
              child: OutlinedButton(
                onPressed: onTap,
                style: OutlinedButton.styleFrom(foregroundColor: adinnRed, side: const BorderSide(color: adinnRed), visualDensity: VisualDensity.compact, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10))),
                child: const Text('View', style: TextStyle(fontWeight: FontWeight.w700)),
              ),
            ),
          ]),
        ),
      ),
    );
  }
}

class _SkeletonCard extends StatelessWidget {
  const _SkeletonCard();

  @override
  Widget build(BuildContext context) {
    Widget bar(double w) => Container(width: w, height: 11, margin: const EdgeInsets.only(top: 9), decoration: BoxDecoration(color: const Color(0xFFEEEEEE), borderRadius: BorderRadius.circular(6)));
    return Container(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(14), border: Border.all(color: const Color(0xFFE5E5E5))),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [bar(130), bar(200), bar(170), bar(150), bar(190)]),
    );
  }
}

class _Message extends StatelessWidget {
  const _Message({required this.icon, required this.title, required this.body, this.action});

  final IconData icon;
  final String title, body;
  final Widget? action;

  @override
  Widget build(BuildContext context) => ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(28, 80, 28, 40),
        children: [
          Icon(icon, size: 48, color: Colors.black26),
          const SizedBox(height: 12),
          Text(title, textAlign: TextAlign.center, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
          const SizedBox(height: 6),
          Text(body, textAlign: TextAlign.center, style: const TextStyle(color: Colors.black54, fontSize: 13)),
          if (action != null) ...[const SizedBox(height: 16), Center(child: action!)],
        ],
      );
}

/// Compact filter panel: Status, Zoho Project Number, Vertical, Print Type, Designer, Submission Date.
class _FilterSheet extends StatefulWidget {
  const _FilterSheet({required this.initial, required this.options});

  final OpsFilters initial;
  final OpsFilterOptions options;

  @override
  State<_FilterSheet> createState() => _FilterSheetState();
}

class _FilterSheetState extends State<_FilterSheet> {
  late OpsFilters _f = widget.initial;
  late final _zoho = TextEditingController(text: widget.initial.zoho);
  static final _api = DateFormat('yyyy-MM-dd');
  static final _show = DateFormat('dd-MMM-yyyy');

  @override
  void dispose() {
    _zoho.dispose();
    super.dispose();
  }

  String _label(List<OpsOption> options, String key, String all) => key.isEmpty ? all : options.firstWhere((o) => o.key == key, orElse: () => OpsOption(key, key)).label;

  Future<void> _pick(String title, List<OpsOption> options, String current, String all, void Function(String) onPicked) async {
    final picked = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      backgroundColor: Colors.white,
      builder: (_) => _OptionPicker(title: title, options: [OpsOption('', all), ...options], current: current),
    );
    if (picked != null) setState(() => onPicked(picked));
  }

  Future<void> _pickDates() async {
    final now = DateTime.now();
    final range = await showDateRangePicker(
      context: context,
      firstDate: DateTime(now.year - 3),
      lastDate: DateTime(now.year + 1, 12, 31),
      initialDateRange: _f.dateFrom.isNotEmpty && _f.dateTo.isNotEmpty ? DateTimeRange(start: DateTime.parse(_f.dateFrom), end: DateTime.parse(_f.dateTo)) : null,
      helpText: 'Submission Date',
    );
    if (range != null) setState(() => _f = _f.copyWith(dateFrom: _api.format(range.start), dateTo: _api.format(range.end)));
  }

  Widget _tile(String label, String value, VoidCallback onTap, {bool set = false}) => Padding(
        padding: const EdgeInsets.only(bottom: 10),
        child: InkWell(
          borderRadius: BorderRadius.circular(12),
          onTap: onTap,
          child: InputDecorator(
            decoration: InputDecoration(labelText: label, isDense: true, border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)), suffixIcon: const Icon(Icons.expand_more_rounded)),
            child: Text(value, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontWeight: set ? FontWeight.w700 : FontWeight.w400, color: set ? const Color(0xFF171717) : Colors.black54)),
          ),
        ),
      );

  @override
  Widget build(BuildContext context) {
    final o = widget.options;
    final dates = _f.dateFrom.isEmpty && _f.dateTo.isEmpty
        ? 'Select Date Range'
        : '${_f.dateFrom.isEmpty ? '…' : _show.format(DateTime.parse(_f.dateFrom))} – ${_f.dateTo.isEmpty ? '…' : _show.format(DateTime.parse(_f.dateTo))}';

    return Padding(
      padding: EdgeInsets.fromLTRB(16, 0, 16, 16 + MediaQuery.of(context).viewInsets.bottom),
      child: SingleChildScrollView(
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
          const Text('Filters', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
          const SizedBox(height: 14),
          _tile('Current Status', _label(o.statuses, _f.status, 'All Status'), () => _pick('Current Status', o.statuses, _f.status, 'All Status', (v) => _f = _f.copyWith(status: v)), set: _f.status.isNotEmpty),
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: TextField(
              key: const Key('ops-zoho'),
              controller: _zoho,
              keyboardType: TextInputType.number,
              maxLength: 100,
              decoration: InputDecoration(labelText: 'Zoho Project Number', hintText: 'Search by Zoho Project Number', isDense: true, counterText: '', border: OutlineInputBorder(borderRadius: BorderRadius.circular(12))),
              onChanged: (v) => _f = _f.copyWith(zoho: v),
            ),
          ),
          _tile('Vertical', o.verticals.isEmpty ? 'No verticals assigned' : _label(o.verticals, _f.vertical, 'All Verticals'), o.verticals.isEmpty ? () {} : () => _pick('Vertical', o.verticals, _f.vertical, 'All Verticals', (v) => _f = _f.copyWith(vertical: v)), set: _f.vertical.isNotEmpty),
          _tile('Print Type', _label(o.printTypes, _f.printType, 'All Print Types'), () => _pick('Print Type', o.printTypes, _f.printType, 'All Print Types', (v) => _f = _f.copyWith(printType: v)), set: _f.printType.isNotEmpty),
          _tile('Designer', _label(o.designers, _f.designer, 'All Designers'), () => _pick('Designer', o.designers, _f.designer, 'All Designers', (v) => _f = _f.copyWith(designer: v)), set: _f.designer.isNotEmpty),
          _tile('Submission Date', dates, _pickDates, set: _f.dateFrom.isNotEmpty || _f.dateTo.isNotEmpty),
          const SizedBox(height: 6),
          Row(children: [
            Expanded(
              child: OutlinedButton(
                key: const Key('ops-sheet-clear'),
                onPressed: () => Navigator.pop(context, const OpsFilters()),
                style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(46), shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12))),
                child: const Text('Clear Filters'),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: FilledButton(
                key: const Key('ops-sheet-apply'),
                onPressed: () => Navigator.pop(context, _f.copyWith(zoho: _zoho.text)),
                style: FilledButton.styleFrom(backgroundColor: adinnRed, minimumSize: const Size.fromHeight(46), shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12))),
                child: const Text('Apply'),
              ),
            ),
          ]),
        ]),
      ),
    );
  }
}

/// A searchable single-choice list (Print Type has 17 entries, Designer can be long).
class _OptionPicker extends StatefulWidget {
  const _OptionPicker({required this.title, required this.options, required this.current});

  final String title;
  final List<OpsOption> options;
  final String current;

  @override
  State<_OptionPicker> createState() => _OptionPickerState();
}

class _OptionPickerState extends State<_OptionPicker> {
  String _q = '';

  @override
  Widget build(BuildContext context) {
    final q = _q.trim().toLowerCase();
    final shown = q.isEmpty ? widget.options : widget.options.where((o) => o.label.toLowerCase().contains(q)).toList();

    return SizedBox(
      height: MediaQuery.of(context).size.height * 0.7,
      child: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(widget.title, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800)),
            const SizedBox(height: 10),
            if (widget.options.length > 6)
              TextField(
                autofocus: true,
                onChanged: (v) => setState(() => _q = v),
                decoration: InputDecoration(hintText: 'Type to search…', prefixIcon: const Icon(Icons.search_rounded), isDense: true, border: OutlineInputBorder(borderRadius: BorderRadius.circular(12))),
              ),
          ]),
        ),
        Expanded(
          child: shown.isEmpty
              ? const Center(child: Text('No matches', style: TextStyle(color: Colors.black45)))
              : ListView.builder(
                  itemCount: shown.length,
                  itemBuilder: (_, i) {
                    final o = shown[i];
                    final selected = o.key == widget.current;
                    return ListTile(
                      title: Text(o.label, style: TextStyle(fontWeight: selected ? FontWeight.w700 : FontWeight.w400, color: selected ? adinnRed : null)),
                      trailing: selected ? const Icon(Icons.check_rounded, color: adinnRed) : null,
                      onTap: () => Navigator.pop(context, o.key),
                    );
                  },
                ),
        ),
      ]),
    );
  }
}
