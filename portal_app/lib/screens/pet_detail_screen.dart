import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import '../ui/ticket.dart';
import '../widgets/auth_image.dart';
import 'media_viewer_screen.dart';
import 'pet_edit_screen.dart';

/// Tierakte: großes Foto, Steckbrief, Übungspläne, Übungen, Dokumente, Befunde.
class PetDetailScreen extends StatefulWidget {
  final int petId;
  final Map<String, dynamic>? initial;
  const PetDetailScreen({super.key, required this.petId, this.initial});

  @override
  State<PetDetailScreen> createState() => _PetDetailScreenState();
}

class _PetDetailScreenState extends State<PetDetailScreen> {
  Map<String, dynamic>? _pet;
  Object? _error;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final p = await apiOf(context).getPetDetail(widget.petId);
      if (mounted) setState(() => _pet = p);
    } catch (e) {
      if (mounted) setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  /// Häkchen in einem Plan der Tierakte – mit PortalData abgeglichen.
  Future<void> _toggle(Map<String, dynamic> plan, int taskId, bool v) async {
    final planId = int.tryParse('${plan['id']}') ?? 0;
    final data = context.read<PortalData>();
    final c = PortalData.checksOf(plan);
    final before = c['$taskId'] ?? false;
    setState(() {
      c['$taskId'] = v;
      plan['checks'] = c;
    });
    try {
      if (data.homework.any((p) => '${p['id']}' == '$planId')) {
        await data.toggleTask(planId, taskId, v);
      } else {
        await data.api.toggleHomeworkTask(planId, taskId, checked: v);
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          c['$taskId'] = before;
          plan['checks'] = c;
        });
      }
      rethrow;
    }
  }

  Future<void> _edit(Map<String, dynamic> pet) async {
    final data = context.read<PortalData>();
    final r = await Navigator.of(context).push<PetEditResult>(MaterialPageRoute(builder: (_) => PetEditScreen(pet: pet)));
    if (r == null || !mounted) return;
    await _load();
    data.load();
    if (r == PetEditResult.deceased && mounted) {
      toast(context, 'Ihre Praxis wurde informiert. Wir fühlen mit Ihnen.');
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final pet = _pet ?? widget.initial ?? const <String, dynamic>{};
    final deceased = PortalData.isDeceased(pet);
    final deceasedAt = Fmt.parse(pet['deceased_date']);
    final name = '${pet['name'] ?? ''}';
    final url = pet['photo_url'] as String?;
    final h = MediaQuery.sizeOf(context).height;

    final timeline = asMaps(pet['timeline']).where((e) {
      final t = '${e['type'] ?? ''}';
      return t == 'document' || t == 'photo' || asMaps(e['media']).isNotEmpty;
    }).toList();
    final media = [for (final e in timeline) ...asMaps(e['media']).map((m) => (m, e))];
    final exercises = asMaps(pet['exercises']);
    final plans = asMaps(pet['homework_plans']);
    final befunde = asMaps(pet['befunde']);

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: _load,
        child: CustomScrollView(slivers: [
          SliverAppBar(
            pinned: true,
            stretch: true,
            expandedHeight: (h * 0.46).clamp(300.0, 440.0),
            backgroundColor: cs.surface,
            surfaceTintColor: Colors.transparent,
            leading: Padding(
              padding: const EdgeInsets.all(8),
              child: _GlassButton(icon: Icons.arrow_back_rounded, onTap: () => Navigator.of(context).maybePop()),
            ),
            actions: [
              if (_pet != null)
                Padding(
                  padding: const EdgeInsets.all(8),
                  child: SizedBox(
                    width: 40,
                    child: _GlassButton(icon: Icons.edit_rounded, tooltip: 'Bearbeiten', onTap: () => _edit(_pet!)),
                  ),
                ),
            ],
            flexibleSpace: LayoutBuilder(builder: (context, c) {
              final top = MediaQuery.paddingOf(context).top;
              final collapsed = c.maxHeight <= kToolbarHeight + top + 20;
              return FlexibleSpaceBar(
                stretchModes: const [StretchMode.zoomBackground],
                titlePadding: const EdgeInsetsDirectional.only(start: 64, bottom: 16, end: 16),
                title: AnimatedOpacity(
                  opacity: collapsed ? 1 : 0,
                  duration: const Duration(milliseconds: 180),
                  child: Text(name, style: AppTheme.serif(20, color: cs.onSurface)),
                ),
                background: Hero(
                  tag: 'pet-${widget.petId}',
                  child: Stack(fit: StackFit.expand, children: [
                    if (url != null && url.isNotEmpty)
                      AuthImage(url: url, errorWidget: _fallback(name))
                    else
                      _fallback(name),
                    DecoratedBox(
                      decoration: BoxDecoration(
                        gradient: LinearGradient(
                          begin: Alignment.topCenter,
                          end: Alignment.bottomCenter,
                          colors: [const Color(0x55000000), Colors.transparent, Colors.transparent, cs.surface],
                          stops: const [0, 0.28, 0.62, 1],
                        ),
                      ),
                    ),
                  ]),
                ),
              );
            }),
          ),
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(24, 0, 24, 6),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(name, style: AppTheme.serif(40, color: cs.onSurface, weight: FontWeight.w700, height: 1.05)),
                const SizedBox(height: 4),
                Text(
                  ['${pet['species'] ?? ''}', '${pet['breed'] ?? ''}'].where((e) => e.trim().isNotEmpty && e != 'null').join(' · '),
                  style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600, fontSize: 15),
                ),
              ]),
            ),
          ),
          if (deceased)
            SliverToBoxAdapter(
              child: PCard(
                color: cs.surfaceContainer,
                shadow: false,
                child: Row(children: [
                  Icon(Icons.local_florist_rounded, color: cs.onSurfaceVariant),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Text(
                      deceasedAt != null ? 'In liebevoller Erinnerung · verstorben am ${Fmt.date(deceasedAt)}' : 'In liebevoller Erinnerung',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                ]),
              ),
            ),
          SliverToBoxAdapter(child: _Facts(pet: pet)),
          if (_loading && _pet == null)
            const SliverToBoxAdapter(child: Padding(padding: EdgeInsets.only(top: 8), child: SkeletonList(count: 3, height: 110)))
          else if (_error != null && _pet == null)
            SliverToBoxAdapter(child: ErrorState(message: ErrorState.friendly(_error!), onRetry: _load))
          else ...[
            if (plans.isNotEmpty) ...[
              const SliverToBoxAdapter(child: SectionTitle('Übungspläne')),
              SliverList.builder(
                itemCount: plans.length,
                itemBuilder: (_, i) => PlanCard(plan: plans[i], showPet: false, onToggle: (t, v) => _toggle(plans[i], t, v)),
              ),
            ],
            if (exercises.isNotEmpty) ...[
              SliverToBoxAdapter(child: SectionTitle('Übungen · ${exercises.length}')),
              SliverList.builder(itemCount: exercises.length, itemBuilder: (_, i) => _ExerciseCard(ex: exercises[i], index: i + 1)),
            ],
            if (media.isNotEmpty) ...[
              SliverToBoxAdapter(child: SectionTitle('Fotos & Dokumente · ${media.length}')),
              SliverToBoxAdapter(child: _MediaStrip(items: media)),
            ],
            if (befunde.isNotEmpty) ...[
              const SliverToBoxAdapter(child: SectionTitle('Befunde')),
              SliverList.builder(itemCount: befunde.length, itemBuilder: (_, i) => _BefundTile(b: befunde[i])),
            ],
            if (plans.isEmpty && exercises.isEmpty && media.isEmpty && befunde.isEmpty)
              SliverToBoxAdapter(
                child: EmptyState(
                  icon: Icons.favorite_border_rounded,
                  title: 'Alles in Ordnung',
                  text: 'Sobald Ihre Praxis Übungen, Fotos oder Befunde für $name freigibt, finden Sie sie hier.',
                ),
              ),
          ],
          const SliverToBoxAdapter(child: SizedBox(height: 48)),
        ]),
      ),
    );
  }

  Widget _fallback(String name) => Container(
        decoration: const BoxDecoration(gradient: AppTheme.sunset),
        child: Stack(children: [
          Positioned(right: -40, top: 40, child: Icon(Icons.pets_rounded, size: 260, color: Colors.white.withValues(alpha: 0.13))),
          Center(
            child: Text(name.isEmpty ? '' : name.characters.first.toUpperCase(),
                style: AppTheme.serif(140, color: Colors.white.withValues(alpha: 0.9), weight: FontWeight.w700)),
          ),
        ]),
      );
}

class _GlassButton extends StatelessWidget {
  final IconData icon;
  final VoidCallback onTap;
  final String? tooltip;
  const _GlassButton({required this.icon, required this.onTap, this.tooltip});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final b = Material(
      color: cs.surface.withValues(alpha: 0.85),
      shape: const CircleBorder(),
      child: InkWell(customBorder: const CircleBorder(), onTap: onTap, child: Icon(icon, color: cs.onSurface)),
    );
    return tooltip == null ? b : Tooltip(message: tooltip!, child: b);
  }
}

/* ── Steckbrief ───────────────────────────────────────────────────── */

class _Facts extends StatelessWidget {
  final Map<String, dynamic> pet;
  const _Facts({required this.pet});

  @override
  Widget build(BuildContext context) {
    String v(String k) {
      final s = '${pet[k] ?? ''}'.trim();
      return s == 'null' ? '' : s;
    }

    final gender = switch (v('gender').toLowerCase()) {
      'male' || 'm' || 'männlich' => 'Männlich',
      'female' || 'f' || 'w' || 'weiblich' => 'Weiblich',
      'male_neutered' || 'kastriert' => 'Männlich, kastriert',
      'female_neutered' || 'sterilisiert' => 'Weiblich, kastriert',
      final s => s.isEmpty ? '' : '${s[0].toUpperCase()}${s.substring(1)}',
    };
    final weight = v('weight');
    final facts = <(IconData, String, String, Color)>[
      if (Fmt.age(pet['birth_date']).isNotEmpty) (Icons.cake_rounded, 'Alter', Fmt.age(pet['birth_date']), AppTheme.peach),
      if (weight.isNotEmpty) (Icons.monitor_weight_rounded, 'Gewicht', '${weight.replaceAll('.', ',')} kg', AppTheme.rose),
      if (gender.isNotEmpty) (Icons.favorite_rounded, 'Geschlecht', gender, AppTheme.violet),
      if (v('color').isNotEmpty) (Icons.palette_rounded, 'Farbe', v('color'), AppTheme.mint),
      if (v('chip_number').isNotEmpty) (Icons.memory_rounded, 'Chip', v('chip_number'), AppTheme.ink),
    ];
    if (facts.isEmpty) return const SizedBox(height: 8);
    final cs = Theme.of(context).colorScheme;
    return SizedBox(
      height: 96,
      child: ListView.separated(
        padding: const EdgeInsets.fromLTRB(20, 12, 20, 8),
        scrollDirection: Axis.horizontal,
        itemCount: facts.length,
        separatorBuilder: (_, __) => const SizedBox(width: 10),
        itemBuilder: (_, i) {
          final (icon, label, value, color) = facts[i];
          final c = color == AppTheme.ink && Theme.of(context).brightness == Brightness.dark ? cs.onSurface : color;
          return Container(
            padding: const EdgeInsets.fromLTRB(14, 10, 18, 10),
            decoration: BoxDecoration(
              color: c.withValues(alpha: 0.1),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              Icon(icon, color: c, size: 22),
              const SizedBox(width: 10),
              Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(label.toUpperCase(), style: TextStyle(fontSize: 10.5, letterSpacing: 1, fontWeight: FontWeight.w800, color: c)),
                ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 190),
                  child: Text(value, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: cs.onSurface)),
                ),
              ]),
            ]),
          );
        },
      ),
    );
  }
}

/* ── Übungen ──────────────────────────────────────────────────────── */

class _ExerciseCard extends StatefulWidget {
  final Map<String, dynamic> ex;
  final int index;
  const _ExerciseCard({required this.ex, required this.index});
  @override
  State<_ExerciseCard> createState() => _ExerciseCardState();
}

class _ExerciseCardState extends State<_ExerciseCard> {
  bool _open = false;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final ex = widget.ex;
    final title = '${ex['title'] ?? 'Übung'}';
    final desc = '${ex['description'] ?? ''}'.trim();
    final video = '${ex['video_url'] ?? ''}'.trim();
    final img = '${ex['image'] ?? ''}'.trim();
    final more = desc.isNotEmpty || video.isNotEmpty || img.isNotEmpty;

    return PCard(
      padding: EdgeInsets.zero,
      onTap: more ? () => setState(() => _open = !_open) : null,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Padding(
          padding: const EdgeInsets.all(16),
          child: Row(children: [
            Container(
              width: 40,
              height: 40,
              alignment: Alignment.center,
              decoration: BoxDecoration(color: AppTheme.mint.withValues(alpha: 0.14), borderRadius: BorderRadius.circular(14)),
              child: Text('${widget.index}', style: AppTheme.serif(19, color: AppTheme.mint, weight: FontWeight.w700)),
            ),
            const SizedBox(width: 14),
            Expanded(child: Text(title, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5))),
            if (video.isNotEmpty) const Padding(padding: EdgeInsets.only(right: 4), child: Icon(Icons.play_circle_fill_rounded, color: AppTheme.rose)),
            if (more)
              AnimatedRotation(
                turns: _open ? 0.5 : 0,
                duration: const Duration(milliseconds: 220),
                child: Icon(Icons.expand_more_rounded, color: cs.onSurfaceVariant),
              ),
          ]),
        ),
        AnimatedSize(
          duration: const Duration(milliseconds: 260),
          curve: Curves.easeOutCubic,
          child: !_open
              ? const SizedBox(width: double.infinity)
              : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  if (img.isNotEmpty) AuthImage(url: img, height: 190, width: double.infinity),
                  if (desc.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.fromLTRB(16, 14, 16, 4),
                      child: Text(desc, style: TextStyle(color: cs.onSurfaceVariant, height: 1.5)),
                    ),
                  if (video.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
                      child: FilledButton.tonalIcon(
                        onPressed: () => openExternal(context, video, fail: 'Video konnte nicht geöffnet werden'),
                        icon: const Icon(Icons.play_arrow_rounded),
                        label: const Text('Video ansehen'),
                      ),
                    ),
                  const SizedBox(height: 16),
                ]),
        ),
      ]),
    );
  }
}

/* ── Fotos & Dokumente ────────────────────────────────────────────── */

class _MediaStrip extends StatelessWidget {
  final List<(Map<String, dynamic>, Map<String, dynamic>)> items;
  const _MediaStrip({required this.items});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final ts = MediaQuery.textScalerOf(context);
    return SizedBox(
      height: 142 + (ts.scale(12.5) + ts.scale(11.5)) * 1.45,
      child: ListView.separated(
        padding: const EdgeInsets.symmetric(horizontal: 20),
        scrollDirection: Axis.horizontal,
        itemCount: items.length,
        separatorBuilder: (_, __) => const SizedBox(width: 12),
        itemBuilder: (context, i) {
          final (m, entry) = items[i];
          final kind = '${m['kind'] ?? 'file'}';
          final url = '${m['url'] ?? ''}';
          final name = '${m['filename'] ?? entry['title'] ?? 'Datei'}';
          final thumb = '${m['thumbnail_url'] ?? ''}';
          final date = Fmt.parse(entry['entry_date'] ?? entry['created_at']);
          final isImg = kind == 'image';
          return GestureDetector(
            onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => MediaViewerScreen(url: url, title: name, kind: kind))),
            child: SizedBox(
              width: 134,
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                ClipRRect(
                  borderRadius: BorderRadius.circular(20),
                  child: SizedBox(
                    width: 134,
                    height: 128,
                    child: isImg
                        ? AuthImage(url: thumb.isNotEmpty ? thumb : url)
                        : Container(
                            color: AppTheme.violet.withValues(alpha: 0.1),
                            child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                              Icon(kind == 'document' ? Icons.description_rounded : Icons.insert_drive_file_rounded, size: 40, color: AppTheme.violet),
                              const SizedBox(height: 6),
                              Text(name.split('.').last.toUpperCase(),
                                  style: const TextStyle(color: AppTheme.violet, fontWeight: FontWeight.w800, fontSize: 12, letterSpacing: 1)),
                            ]),
                          ),
                  ),
                ),
                const SizedBox(height: 6),
                Text(name, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 12.5, height: 1.3)),
                if (date != null) Text(Fmt.date(date), maxLines: 1, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 11.5, height: 1.3)),
              ]),
            ),
          );
        },
      ),
    );
  }
}

/* ── Befunde ──────────────────────────────────────────────────────── */

class _BefundTile extends StatelessWidget {
  final Map<String, dynamic> b;
  const _BefundTile({required this.b});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final date = Fmt.parse(b['datum'] ?? b['date']);
    final title = '${b['title'] ?? 'Befundbogen'}';
    return PCard(
      onTap: () => openExternal(context, b['pdf_url'] as String?, fail: 'PDF konnte nicht geöffnet werden'),
      child: Row(children: [
        const IconBadge(Icons.description_rounded, color: AppTheme.mint),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: const TextStyle(fontWeight: FontWeight.w800)),
            if (date != null) Text(Fmt.date(date), style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
          ]),
        ),
        Icon(Icons.open_in_new_rounded, color: cs.onSurfaceVariant, size: 20),
      ]),
    );
  }
}
