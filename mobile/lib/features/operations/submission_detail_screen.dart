import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/api_client.dart';
import '../../core/file_access.dart';
import '../../core/theme.dart';
import 'submissions_data.dart';

/// Read-only detail of one Incoming Submission. Review actions arrive with the Job Review screen.
class SubmissionDetailScreen extends ConsumerWidget {
  const SubmissionDetailScreen({super.key, required this.printJobId});

  final String printJobId;

  Future<void> _openFile(BuildContext context, WidgetRef ref, OpsFile file) async {
    final messenger = ScaffoldMessenger.of(context);
    messenger.showSnackBar(SnackBar(content: Text('Downloading ${file.name}…'), duration: const Duration(seconds: 2)));
    try {
      final files = ref.read(fileAccessProvider);
      await files.open(await files.download(file.url, file.name));
    } on FileAccessException catch (e) {
      messenger.showSnackBar(SnackBar(content: Text(e.message)));
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final detail = ref.watch(opsDetailProvider(printJobId));

    return Scaffold(
      appBar: AppBar(title: Text(printJobId)),
      body: RefreshIndicator(
        color: adinnRed,
        onRefresh: () async {
          ref.invalidate(opsDetailProvider(printJobId));
          await ref.read(opsDetailProvider(printJobId).future).catchError((_) => OpsSubmissionDetail(summary: OpsSubmission(id: 0, printJobId: '', taskName: '', verticalLabel: '', status: '', statusLabel: '', statusTone: '')));
        },
        child: detail.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => ListView(padding: const EdgeInsets.fromLTRB(28, 90, 28, 40), children: [
            Icon((e is ApiException && e.statusCode == 404) ? Icons.lock_outline_rounded : Icons.cloud_off_rounded, size: 48, color: Colors.black26),
            const SizedBox(height: 12),
            Text(
              (e is ApiException && e.statusCode == 404) ? 'This submission is not in your verticals, or it no longer exists.' : (e is ApiException ? e.message : 'Could not load this submission.'),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 14),
            Center(child: FilledButton(onPressed: () => ref.invalidate(opsDetailProvider(printJobId)), style: FilledButton.styleFrom(backgroundColor: adinnRed), child: const Text('Retry'))),
          ]),
          data: (d) {
            final s = d.summary;
            final tone = opsTone(s.statusTone);
            return ListView(padding: const EdgeInsets.fromLTRB(14, 12, 14, 40), children: [
              Row(children: [
                Expanded(child: Text(s.taskName, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800))),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(color: tone.bg, borderRadius: BorderRadius.circular(99)),
                  child: Text(s.statusLabel, style: TextStyle(color: tone.fg, fontSize: 12, fontWeight: FontWeight.w700)),
                ),
              ]),
              const SizedBox(height: 12),
              _Section('Submission', [
                ('Print Job ID', s.printJobId),
                ('Zoho Project Number', s.zoho),
                ('Client', s.client),
                ('Vertical', s.verticalLabel),
                ('Designer Name', s.designer),
                ('Submitted to Operations', d.submittedLabel),
              ]),
              _Section('Printing Details', [
                ('Print Type', s.printTypeLabel),
                ('Material', s.material),
                ('Sq. Ft.', s.sqFt == null ? null : (s.sqFt! % 1 == 0 ? s.sqFt!.toStringAsFixed(0) : s.sqFt!.toStringAsFixed(2))),
                ('Requested Delivery (Designer-provided)', s.deliveryLabel),
                ('Operations Team', d.teamLabel),
                ('Total Creatives', d.totalCreatives?.toString()),
              ]),
              _Card(title: 'WeTransfer Links', children: [
                if (d.links.isEmpty) const Text('No WeTransfer links were added.', style: TextStyle(color: Colors.black54)),
                for (final link in d.links)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    dense: true,
                    leading: const Icon(Icons.link_rounded, color: adinnRed),
                    title: Text(link, style: const TextStyle(color: adinnRed, fontWeight: FontWeight.w600)),
                    onTap: () => launchUrl(Uri.parse(link), mode: LaunchMode.externalApplication),
                  ),
              ]),
              _Card(title: 'Printing Files', children: [
                if (d.files.isEmpty) const Text('No printing files were uploaded.', style: TextStyle(color: Colors.black54)),
                for (final f in d.files)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    dense: true,
                    leading: const Icon(Icons.insert_drive_file_outlined, color: adinnRed),
                    title: Text(f.name, style: const TextStyle(fontWeight: FontWeight.w600)),
                    subtitle: f.size == null ? null : Text('${(f.size! / 1048576).toStringAsFixed(1)} MB'),
                    trailing: const Icon(Icons.download_rounded),
                    onTap: () => _openFile(context, ref, f),
                  ),
              ]),
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(color: const Color(0xFFF5F5F5), borderRadius: BorderRadius.circular(10)),
                child: const Text('Review actions (approve, request correction, schedule) will be available on the Job Review screen.', style: TextStyle(fontSize: 12, color: Colors.black54)),
              ),
            ]);
          },
        ),
      ),
    );
  }
}

class _Card extends StatelessWidget {
  const _Card({required this.title, required this.children});

  final String title;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Container(
        margin: const EdgeInsets.only(bottom: 12),
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(14), border: Border.all(color: const Color(0xFFE5E5E5))),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
          const SizedBox(height: 8),
          ...children,
        ]),
      );
}

class _Section extends StatelessWidget {
  const _Section(this.title, this.rows);

  final String title;
  final List<(String, String?)> rows;

  @override
  Widget build(BuildContext context) => _Card(title: title, children: [
        for (final (label, value) in rows)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 5),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Expanded(flex: 5, child: Text(label, style: const TextStyle(fontSize: 12, color: Colors.black54))),
              Expanded(flex: 6, child: Text(value ?? '—', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600))),
            ]),
          ),
      ]);
}
