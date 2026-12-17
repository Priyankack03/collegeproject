import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../services/auth_provider.dart';
import '../theme/gmu_theme.dart';

class NavItemDef {
  final String route;
  final String label;
  final IconData icon;

  const NavItemDef({
    required this.route,
    required this.label,
    required this.icon,
  });
}

class NavSectionDef {
  final String title;
  final List<NavItemDef> items;

  const NavSectionDef({required this.title, required this.items});
}

class AppShell extends StatefulWidget {
  final String currentRoute;
  final ValueChanged<String> onNavigate;
  final Widget child;

  const AppShell({
    super.key,
    required this.currentRoute,
    required this.onNavigate,
    required this.child,
  });

  @override
  State<AppShell> createState() => _AppShellState();
}

class _AppShellState extends State<AppShell> {
  final GlobalKey<ScaffoldState> _scaffoldKey = GlobalKey<ScaffoldState>();
  final ScrollController _scrollCtrl = ScrollController();

  @override
  void didUpdateWidget(covariant AppShell oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.currentRoute != widget.currentRoute && _scrollCtrl.hasClients) {
      _scrollCtrl.jumpTo(0);
    }
  }

  @override
  void dispose() {
    _scrollCtrl.dispose();
    super.dispose();
  }

  List<NavSectionDef> _sectionsFor({
    required bool isDriver,
    required bool isBunk,
    required bool isStudent,
  }) {
    if (isStudent) {
      return const [
        NavSectionDef(
          title: 'STUDENT PORTAL',
          items: [
            NavItemDef(route: '/', label: 'Home', icon: Icons.home_outlined),
            NavItemDef(route: '/bus-route', label: 'Bus Route', icon: Icons.route_outlined),
            NavItemDef(route: '/live-bus', label: 'Live Bus Tracking', icon: Icons.location_on_outlined),
          ],
        ),
      ];
    }
    if (isDriver) {
      return const [
        NavSectionDef(
          title: 'DRIVER OPERATIONS',
          items: [
            NavItemDef(route: '/', label: 'Driver Dashboard', icon: Icons.dashboard_outlined),
            NavItemDef(route: '/live-tracking', label: 'Live Trip Tracking', icon: Icons.gps_fixed),
            NavItemDef(route: '/raise-ticket', label: 'Raise Fuel Ticket', icon: Icons.confirmation_number_outlined),
            NavItemDef(route: '/ticket-history', label: 'My Fuel Ticket History', icon: Icons.history_outlined),
            NavItemDef(route: '/my-qr', label: 'My QR Code', icon: Icons.qr_code_2),
            NavItemDef(route: '/driver-route', label: 'Assigned Bus Route', icon: Icons.route_outlined),
          ],
        ),
      ];
    }
    if (isBunk) {
      return const [
        NavSectionDef(
          title: 'FUEL STATION OPERATIONS',
          items: [
            NavItemDef(route: '/', label: 'QR Scanner', icon: Icons.qr_code_scanner),
            NavItemDef(route: '/bunk-bills', label: 'Driver Scanned Bills', icon: Icons.receipt_long_outlined),
            NavItemDef(route: '/bunk-analytics', label: 'Analytics & Reports', icon: Icons.bar_chart_outlined),
          ],
        ),
      ];
    }
    return const [
      NavSectionDef(
        title: 'OVERVIEW',
        items: [
          NavItemDef(route: '/', label: 'Dashboard', icon: Icons.dashboard_outlined),
        ],
      ),
      NavSectionDef(
        title: 'FUEL MANAGEMENT',
        items: [
          NavItemDef(route: '/tickets', label: 'Fuel Tickets', icon: Icons.confirmation_number_outlined),
        ],
      ),
      NavSectionDef(
        title: 'FLEET & ACCOUNTS',
        items: [
          NavItemDef(route: '/fleet', label: 'Fleet Management', icon: Icons.directions_bus_outlined),
          NavItemDef(route: '/schedules', label: 'Bus Schedules', icon: Icons.schedule_outlined),
          NavItemDef(route: '/users', label: 'User Accounts', icon: Icons.manage_accounts_outlined),
        ],
      ),
      NavSectionDef(
        title: 'COMPLIANCE & LOGS',
        items: [
          NavItemDef(route: '/audit', label: 'Audit Trail', icon: Icons.assignment_outlined),
        ],
      ),
    ];
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final user = auth.user;
    final isDriver = auth.isDriver;
    final isBunk = auth.isBunk;
    final isStudent = auth.isStudent;
    final showSidebar = !isStudent;
    final isDesktop = MediaQuery.of(context).size.width >= 768;
    final sections = _sectionsFor(isDriver: isDriver, isBunk: isBunk, isStudent: isStudent);

    return Scaffold(
      key: _scaffoldKey,
      backgroundColor: GmuColors.slate50,
      drawer: (isDesktop || !showSidebar)
          ? null
          : Drawer(
              backgroundColor: GmuColors.maroonDark,
              width: 270,
              child: SafeArea(
                child: Column(
                  children: [
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text(
                            'MENU',
                            style: TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w800,
                              color: GmuColors.gold,
                              letterSpacing: 1.2,
                            ),
                          ),
                          IconButton(
                            onPressed: () => Navigator.of(context).pop(),
                            icon: const Icon(Icons.close, color: Color(0xFFFECDD3), size: 20),
                          ),
                        ],
                      ),
                    ),
                    const Divider(color: Color(0x66881337), height: 1),
                    Expanded(child: _buildSidebarContent(sections, auth, closeDrawer: true)),
                  ],
                ),
              ),
            ),
      body: Column(
        children: [
          // Top GM University Maroon Header
          Container(
            decoration: const BoxDecoration(
              color: GmuColors.maroon,
              border: Border(bottom: BorderSide(color: GmuColors.maroonDeep)),
              boxShadow: [BoxShadow(color: Colors.black26, blurRadius: 6, offset: Offset(0, 2))],
            ),
            child: SafeArea(
              bottom: false,
              child: Container(
                height: 64,
                padding: EdgeInsets.symmetric(horizontal: isDesktop ? 16 : 8),
                child: Row(
              children: [
                if (!isDesktop && showSidebar)
                  IconButton(
                    onPressed: () => _scaffoldKey.currentState?.openDrawer(),
                    icon: const Icon(Icons.menu, color: GmuColors.gold),
                    tooltip: 'Toggle Navigation Drawer',
                  ),
                Image.asset('assets/images/gmu_emblem.png', height: isDesktop ? 44 : 32),
                SizedBox(width: isDesktop ? 12 : 8),
                Expanded(
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Flexible(
                            child: FittedBox(
                              fit: BoxFit.scaleDown,
                              alignment: Alignment.centerLeft,
                              child: Text(
                                'GM UNIVERSITY',
                                maxLines: 1,
                                style: TextStyle(
                                  color: GmuColors.gold,
                                  fontSize: isDesktop ? 18 : 13.5,
                                  fontWeight: FontWeight.w800,
                                  fontFamily: 'serif',
                                  letterSpacing: isDesktop ? 1.0 : 0.4,
                                ),
                              ),
                            ),
                          ),
                          if (isDesktop) ...[
                            const SizedBox(width: 8),
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                              decoration: BoxDecoration(
                                color: GmuColors.goldMuted.withValues(alpha: 0.2),
                                borderRadius: BorderRadius.circular(4),
                                border: Border.all(color: GmuColors.goldMuted.withValues(alpha: 0.35)),
                              ),
                              child: Text(
                                isDriver
                                    ? 'DRIVER PORTAL'
                                    : (isBunk
                                        ? 'FUEL STATION PORTAL'
                                        : (isStudent ? 'STUDENT PORTAL' : 'FLEET PORTAL')),
                                style: const TextStyle(
                                  fontSize: 9,
                                  fontWeight: FontWeight.w800,
                                  color: GmuColors.gold,
                                  letterSpacing: 1.2,
                                ),
                              ),
                            ),
                          ],
                        ],
                      ),
                      const Text(
                        'Innovating Minds',
                        style: TextStyle(
                          fontSize: 11,
                          fontStyle: FontStyle.italic,
                          fontFamily: 'serif',
                          color: Color(0xCCF6D782),
                        ),
                      ),
                    ],
                  ),
                ),
                if (user != null)
                  Container(
                    padding: EdgeInsets.symmetric(horizontal: isDesktop ? 10 : 7, vertical: 6),
                    decoration: BoxDecoration(
                      color: GmuColors.maroonDeep.withValues(alpha: 0.75),
                      borderRadius: BorderRadius.circular(8),
                      border: Border.all(color: GmuColors.goldMuted.withValues(alpha: 0.3)),
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        const Icon(Icons.person_outline, size: 14, color: GmuColors.goldMuted),
                        const SizedBox(width: 5),
                        ConstrainedBox(
                          constraints: BoxConstraints(maxWidth: isDesktop ? 150 : 62),
                          child: Text(
                            user.fullName.isNotEmpty ? user.fullName : user.username,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(fontSize: isDesktop ? 12 : 11, fontWeight: FontWeight.w600, color: GmuColors.gold),
                          ),
                        ),
                        const SizedBox(width: 6),
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                          decoration: BoxDecoration(
                            color: GmuColors.goldMuted,
                            borderRadius: BorderRadius.circular(4),
                          ),
                          child: Text(
                            user.role,
                            style: const TextStyle(
                              fontSize: 9.5,
                              fontWeight: FontWeight.w800,
                              color: GmuColors.maroon,
                              letterSpacing: 0.5,
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                if (!showSidebar && user != null) ...[
                  const SizedBox(width: 8),
                  Tooltip(
                    message: 'Sign Out',
                    child: InkWell(
                      borderRadius: BorderRadius.circular(8),
                      onTap: () async => await auth.logout(),
                      child: Container(
                        padding: EdgeInsets.symmetric(horizontal: isDesktop ? 10 : 8, vertical: 6),
                        decoration: BoxDecoration(
                          color: GmuColors.maroonDeep.withValues(alpha: 0.75),
                          borderRadius: BorderRadius.circular(8),
                          border: Border.all(color: GmuColors.goldMuted.withValues(alpha: 0.3)),
                        ),
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            const Icon(Icons.logout, size: 15, color: Color(0xFFFDA4AF)),
                            if (isDesktop) ...[
                              const SizedBox(width: 5),
                              const Text(
                                'Sign Out',
                                style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Color(0xFFFECDD3)),
                              ),
                            ],
                          ],
                        ),
                      ),
                    ),
                  ),
                ],
                ],
              ),
            ),
          ),
        ),

          // Main Content + Desktop Persistent Sidebar
          Expanded(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (isDesktop && showSidebar)
                  Container(
                    width: 256,
                    decoration: const BoxDecoration(
                      color: GmuColors.maroonDark,
                      border: Border(right: BorderSide(color: Color(0x664C0519))),
                    ),
                    child: _buildSidebarContent(sections, auth, closeDrawer: false),
                  ),
                Expanded(
                  child: Align(
                    alignment: Alignment.topLeft,
                    child: Scrollbar(
                      controller: _scrollCtrl,
                      interactive: true,
                      child: SingleChildScrollView(
                        controller: _scrollCtrl,
                        physics: const AlwaysScrollableScrollPhysics(),
                        padding: EdgeInsets.all(isDesktop ? 24 : 14),
                        child: SafeArea(
                          top: false,
                          child: SizedBox(
                            width: double.infinity,
                            child: widget.child,
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildSidebarContent(List<NavSectionDef> sections, AuthProvider auth, {required bool closeDrawer}) {
    return Padding(
      padding: const EdgeInsets.all(14),
      child: Column(
        children: [
          Expanded(
            child: ListView(
              children: [
                for (final sec in sections) ...[
                  Padding(
                    padding: const EdgeInsets.only(left: 10, top: 8, bottom: 6),
                    child: Text(
                      sec.title,
                      style: const TextStyle(
                        fontSize: 10,
                        fontWeight: FontWeight.w800,
                        color: GmuColors.goldMuted,
                        letterSpacing: 1.2,
                      ),
                    ),
                  ),
                  for (final item in sec.items)
                    _SidebarNavButton(
                      item: item,
                      isActive: _isRouteActive(item.route),
                      onTap: () {
                        if (closeDrawer) Navigator.of(context).pop();
                        widget.onNavigate(item.route);
                      },
                    ),
                  const SizedBox(height: 12),
                ],
              ],
            ),
          ),
          const Divider(color: Color(0x66881337)),
          const SizedBox(height: 6),
          InkWell(
            borderRadius: BorderRadius.circular(8),
            onTap: () async {
              if (closeDrawer) Navigator.of(context).pop();
              await auth.logout();
            },
            child: Container(
              width: double.infinity,
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
              child: const Row(
                children: [
                  Icon(Icons.logout, size: 17, color: Color(0xFFFDA4AF)),
                  SizedBox(width: 10),
                  Text(
                    'Sign Out',
                    style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: Color(0xFFFECDD3)),
                  ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }

  bool _isRouteActive(String route) {
    if (route == '/') return widget.currentRoute == '/';
    if (route == '/bus-route' && widget.currentRoute.startsWith('/student-timeline/')) return true;
    return widget.currentRoute == route;
  }
}

class _SidebarNavButton extends StatelessWidget {
  final NavItemDef item;
  final bool isActive;
  final VoidCallback onTap;

  const _SidebarNavButton({
    required this.item,
    required this.isActive,
    required this.onTap,
  });

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 4),
      child: InkWell(
        borderRadius: BorderRadius.circular(8),
        onTap: onTap,
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
          decoration: BoxDecoration(
            color: isActive ? GmuColors.maroon : Colors.transparent,
            borderRadius: BorderRadius.circular(8),
            border: isActive
                ? const Border(
                    left: BorderSide(color: GmuColors.goldMuted, width: 4),
                  )
                : null,
          ),
          child: Row(
            children: [
              Icon(item.icon, size: 17, color: GmuColors.goldMuted),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  item.label,
                  style: TextStyle(
                    fontSize: 12.5,
                    fontWeight: FontWeight.w600,
                    color: isActive ? GmuColors.gold : const Color(0xCCFFE4E6),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
