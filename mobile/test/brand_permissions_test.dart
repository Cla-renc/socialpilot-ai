import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:socialpilot_ai/main.dart';

class _TestStorage implements AppStorage {
  String? token = 'test-token';
  int? selectedBrandId;

  @override
  Future<void> clearSelectedBrandId() async => selectedBrandId = null;

  @override
  Future<void> clearToken() async => token = null;

  @override
  Future<int?> readSelectedBrandId() async => selectedBrandId;

  @override
  Future<String?> readToken() async => token;

  @override
  Future<void> writeSelectedBrandId(int id) async => selectedBrandId = id;

  @override
  Future<void> writeToken(String token) async => this.token = token;
}

Map<String, bool> _ownerPermissionsMap() => const {
  'view_brand': true,
  'edit_brand': true,
  'manage_brand_settings': true,
  'delete_brand': true,
  'manage_brand_members': true,
  'view_posts': true,
  'create_posts': true,
  'view_content_drafts': true,
  'create_content_drafts': true,
  'edit_content_drafts': true,
  'delete_content_drafts': true,
  'request_approval': true,
  'approve_content': true,
};

Map<String, bool> _memberPermissionsMap({
  bool manageMembers = false,
  bool requestApproval = false,
  bool approveContent = false,
}) => {
  'view_brand': true,
  'edit_brand': false,
  'manage_brand_settings': false,
  'delete_brand': false,
  'manage_brand_members': manageMembers,
  'view_posts': true,
  'create_posts': false,
  'view_content_drafts': true,
  'create_content_drafts': false,
  'edit_content_drafts': false,
  'delete_content_drafts': false,
  'request_approval': requestApproval,
  'approve_content': approveContent,
};

Map<String, dynamic> _brandJson({
  int id = 101,
  int? userId = 9001,
  String name = 'Synthetic Studio',
  String status = 'active',
  String? role,
  String? membershipStatus,
  dynamic permissions,
  bool includeRoleFields = true,
}) {
  return <String, dynamic>{
    'id': id,
    'user_id': ?userId,
    'name': name,
    'status': status,
    'industry': 'Technology',
    if (includeRoleFields) 'current_user_role': role,
    if (includeRoleFields) 'current_user_membership_status': membershipStatus,
    if (includeRoleFields) 'permissions': permissions,
  };
}

void main() {
  group('BrandPermissions & Brand model parsing', () {
    test('1. parses complete backend response for owner', () {
      final brand = Brand.fromJson(
        _brandJson(
          userId: 501,
          role: 'owner',
          membershipStatus: null,
          permissions: _ownerPermissionsMap(),
        ),
      );

      expect(brand.userId, 501);
      expect(brand.currentUserRole, 'owner');
      expect(brand.currentUserMembershipStatus, isNull);
      expect(brand.roleLabel, 'Owner');
      expect(brand.isInactiveMember, isFalse);
      expect(brand.permissions.viewBrand, isTrue);
      expect(brand.permissions.editBrand, isTrue);
      expect(brand.permissions.manageBrandSettings, isTrue);
      expect(brand.permissions.deleteBrand, isTrue);
      expect(brand.permissions.manageBrandMembers, isTrue);
      expect(brand.permissions.viewPosts, isTrue);
      expect(brand.permissions.createPosts, isTrue);
      expect(brand.permissions.viewContentDrafts, isTrue);
      expect(brand.permissions.createContentDrafts, isTrue);
      expect(brand.permissions.editContentDrafts, isTrue);
      expect(brand.permissions.deleteContentDrafts, isTrue);
      expect(brand.permissions.requestApproval, isTrue);
      expect(brand.permissions.approveContent, isTrue);
    });

    test('2. parses complete backend response for active admin', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'admin',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(
            manageMembers: true,
            requestApproval: true,
            approveContent: true,
          ),
        ),
      );

      expect(brand.roleLabel, 'Admin');
      expect(brand.membershipStatusLabel, 'Active');
      expect(brand.isInactiveMember, isFalse);
      expect(brand.permissions.viewBrand, isTrue);
      expect(brand.permissions.editBrand, isFalse);
      expect(brand.permissions.deleteBrand, isFalse);
      expect(brand.permissions.manageBrandMembers, isTrue);
      expect(brand.permissions.requestApproval, isTrue);
      expect(brand.permissions.approveContent, isTrue);
    });

    test('3. parses complete backend response for active editor', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'editor',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(requestApproval: true),
        ),
      );

      expect(brand.roleLabel, 'Editor');
      expect(brand.membershipStatusLabel, 'Active');
      expect(brand.permissions.viewBrand, isTrue);
      expect(brand.permissions.manageBrandMembers, isFalse);
      expect(brand.permissions.requestApproval, isTrue);
      expect(brand.permissions.approveContent, isFalse);
    });

    test('4. parses complete backend response for active reviewer', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'reviewer',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(approveContent: true),
        ),
      );

      expect(brand.roleLabel, 'Reviewer');
      expect(brand.membershipStatusLabel, 'Active');
      expect(brand.permissions.viewBrand, isTrue);
      expect(brand.permissions.requestApproval, isFalse);
      expect(brand.permissions.approveContent, isTrue);
    });

    test('5. parses complete backend response for active viewer', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'viewer',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(),
        ),
      );

      expect(brand.roleLabel, 'Viewer');
      expect(brand.membershipStatusLabel, 'Active');
      expect(brand.permissions.viewBrand, isTrue);
      expect(brand.permissions.viewPosts, isTrue);
      expect(brand.permissions.viewContentDrafts, isTrue);
      expect(brand.permissions.editBrand, isFalse);
      expect(brand.permissions.createPosts, isFalse);
      expect(brand.permissions.requestApproval, isFalse);
      expect(brand.permissions.approveContent, isFalse);
    });

    test('6. legacy response without new fields fails closed', () {
      final brand = Brand.fromJson(
        _brandJson(includeRoleFields: false, userId: 777),
      );

      expect(brand.id, 101);
      expect(brand.userId, 777);
      expect(brand.currentUserRole, isNull);
      expect(brand.currentUserMembershipStatus, isNull);
      expect(brand.permissions, BrandPermissions.empty);
      expect(brand.permissions.viewBrand, isFalse);
      expect(brand.permissions.editBrand, isFalse);
      expect(brand.permissions.deleteBrand, isFalse);
    });

    test('7. response with null membership metadata fails closed', () {
      final brand = Brand.fromJson(
        _brandJson(role: null, membershipStatus: null, permissions: null),
      );

      expect(brand.currentUserRole, isNull);
      expect(brand.currentUserMembershipStatus, isNull);
      expect(brand.roleLabel, isNull);
      expect(brand.membershipStatusLabel, isNull);
      expect(brand.permissions, BrandPermissions.empty);
    });

    test('8. response with missing permission keys defaults missing keys to false', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'viewer',
          membershipStatus: 'active',
          permissions: {'view_brand': true},
        ),
      );

      expect(brand.permissions.viewBrand, isTrue);
      expect(brand.permissions.editBrand, isFalse);
      expect(brand.permissions.manageBrandSettings, isFalse);
      expect(brand.permissions.deleteBrand, isFalse);
      expect(brand.permissions.manageBrandMembers, isFalse);
      expect(brand.permissions.viewPosts, isFalse);
      expect(brand.permissions.createPosts, isFalse);
      expect(brand.permissions.viewContentDrafts, isFalse);
      expect(brand.permissions.createContentDrafts, isFalse);
      expect(brand.permissions.editContentDrafts, isFalse);
      expect(brand.permissions.deleteContentDrafts, isFalse);
      expect(brand.permissions.requestApproval, isFalse);
      expect(brand.permissions.approveContent, isFalse);
    });

    test('9. unexpected permission value types do not grant permission', () {
      final perms = BrandPermissions.fromJson({
        'view_brand': 'true',
        'edit_brand': 1,
        'manage_brand_settings': '1',
        'delete_brand': ['true'],
        'manage_brand_members': {'allowed': true},
        'view_posts': true,
      });

      expect(perms.viewBrand, isFalse);
      expect(perms.editBrand, isFalse);
      expect(perms.manageBrandSettings, isFalse);
      expect(perms.deleteBrand, isFalse);
      expect(perms.manageBrandMembers, isFalse);
      expect(perms.viewPosts, isTrue);
    });

    test('10. unknown role or membership status fails closed and labels safely', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'superadmin',
          membershipStatus: 'paused_forever',
          permissions: null,
        ),
      );

      expect(brand.hasRecognizedRole, isFalse);
      expect(brand.roleLabel, 'Unknown role');
      expect(brand.membershipStatusLabel, 'Unknown status');
      expect(brand.isInactiveMember, isTrue);
      expect(brand.permissions, BrandPermissions.empty);
    });

    test('does not infer permissions from owner role name when permissions empty', () {
      final brand = Brand.fromJson(
        _brandJson(
          role: 'owner',
          membershipStatus: null,
          permissions: <String, dynamic>{},
        ),
      );

      expect(brand.roleLabel, 'Owner');
      expect(brand.permissions, BrandPermissions.empty);
    });

    test('inactive member statuses are flagged as inactive', () {
      for (final status in const ['pending', 'suspended', 'revoked']) {
        final brand = Brand.fromJson(
          _brandJson(
            role: 'admin',
            membershipStatus: status,
            permissions: BrandPermissions.empty.toJson(),
          ),
        );
        expect(brand.isInactiveMember, isTrue);
        expect(brand.membershipStatusLabel, isNotNull);
      }
    });
  });

  group('Widget permission enforcement', () {
    testWidgets('BrandListScreen shows owner controls and hides unauthorized member controls', (
      tester,
    ) async {
      final service = AuthService(
        storage: _TestStorage(),
        client: MockClient((request) async {
          return http.Response(
            jsonEncode({
              'data': [
                _brandJson(
                  id: 1,
                  name: 'Owned Brand',
                  role: 'owner',
                  membershipStatus: null,
                  permissions: _ownerPermissionsMap(),
                ),
                _brandJson(
                  id: 2,
                  name: 'Viewer Brand',
                  role: 'viewer',
                  membershipStatus: 'active',
                  permissions: _memberPermissionsMap(),
                ),
                _brandJson(
                  id: 3,
                  name: 'Suspended Brand',
                  role: 'admin',
                  membershipStatus: 'suspended',
                  permissions: BrandPermissions.empty.toJson(),
                ),
              ],
            }),
            200,
          );
        }),
      );

      await tester.pumpWidget(
        MaterialApp(
          home: BrandListScreen(service: service, storage: _TestStorage()),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('Owned Brand'), findsOneWidget);
      expect(find.text('Viewer Brand'), findsOneWidget);
      expect(find.text('Suspended Brand'), findsOneWidget);

      expect(find.text('Owner'), findsOneWidget);
      expect(find.text('Viewer · Active'), findsOneWidget);
      expect(find.text('Admin · Suspended'), findsOneWidget);

      // Only the owned brand should expose Edit and Delete buttons.
      expect(find.byTooltip('Edit brand'), findsOneWidget);
      expect(find.byTooltip('Delete brand'), findsOneWidget);
    });

    testWidgets('BrandDetailScreen hides edit/settings/social actions for viewer', (
      tester,
    ) async {
      final viewerBrand = Brand.fromJson(
        _brandJson(
          id: 20,
          name: 'Viewer Workspace',
          role: 'viewer',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(),
        ),
      );

      final service = AuthService(
        storage: _TestStorage(),
        client: MockClient((request) async {
          if (request.url.path.endsWith('/overview')) {
            return http.Response(
              jsonEncode({
                'data': {
                  'connected_accounts': 1,
                  'content_drafts': 2,
                  'posts': 3,
                  'campaigns': 0,
                },
              }),
              200,
            );
          }
          return http.Response(
            jsonEncode({
              'data': [
                {
                  'id': 9,
                  'provider': 'youtube',
                  'display_name': 'Viewer Channel',
                  'status': 'connected',
                  'provider_account_id': 'yt-9',
                },
              ],
              'providers': [
                {
                  'provider': 'instagram',
                  'name': 'Instagram',
                  'status': 'ready',
                  'configured': true,
                },
              ],
            }),
            200,
          );
        }),
      );

      await tester.pumpWidget(
        MaterialApp(
          home: BrandDetailScreen(
            brand: viewerBrand,
            onChanged: () {},
            service: service,
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('Viewer · Active'), findsOneWidget);
      expect(find.text('Content drafts: 2'), findsOneWidget);
      expect(find.text('Edit'), findsNothing);
      expect(find.text('Pause'), findsNothing);
      expect(find.text('Activate'), findsNothing);
      expect(find.byTooltip('Connect Instagram'), findsNothing);
      expect(find.byType(PopupMenuButton<String>), findsNothing);
    });

    testWidgets('BrandDetailScreen fails closed when view_brand is false', (
      tester,
    ) async {
      final legacyBrand = Brand.fromJson(
        _brandJson(id: 21, name: 'Legacy Brand', includeRoleFields: false),
      );

      var apiCalled = false;
      final service = AuthService(
        storage: _TestStorage(),
        client: MockClient((request) async {
          apiCalled = true;
          return http.Response('{}', 200);
        }),
      );

      await tester.pumpWidget(
        MaterialApp(
          home: BrandDetailScreen(
            brand: legacyBrand,
            onChanged: () {},
            service: service,
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(apiCalled, isFalse);
      expect(
        find.text('You do not have permission to view this brand.'),
        findsOneWidget,
      );
      expect(find.text('Edit'), findsNothing);
    });

    testWidgets('ContentDraftDetailScreen gates schedule, save, and delete by permissions', (
      tester,
    ) async {
      final reviewerBrand = Brand.fromJson(
        _brandJson(
          id: 30,
          name: 'Reviewer Brand',
          role: 'reviewer',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(approveContent: true),
        ),
      );

      final service = AuthService(
        storage: _TestStorage(),
        client: MockClient((request) async {
          return http.Response(
            jsonEncode({
              'data': {
                'id': 55,
                'title': 'Launch Draft',
                'hook': 'Big news',
                'body': 'Body copy',
                'caption': 'Caption copy',
                'call_to_action': 'Learn more',
                'hashtags': ['#launch'],
                'platform': 'linkedin',
              },
            }),
            200,
          );
        }),
      );

      await tester.pumpWidget(
        MaterialApp(
          home: ContentDraftDetailScreen(
            brand: reviewerBrand,
            draftId: 55,
            service: service,
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('Launch Draft'), findsWidgets);
      expect(find.byTooltip('Schedule post'), findsNothing);
      expect(find.byTooltip('Save'), findsNothing);
      expect(find.byTooltip('Delete'), findsNothing);
      expect(find.text('Save changes'), findsNothing);
    });

    testWidgets('SchedulePostScreen gates create_posts and request_approval', (
      tester,
    ) async {
      final editorBrand = Brand.fromJson(
        _brandJson(
          id: 40,
          name: 'Editor Brand',
          role: 'editor',
          membershipStatus: 'active',
          permissions: _memberPermissionsMap(requestApproval: true),
        ),
      );

      final service = AuthService(
        storage: _TestStorage(),
        client: MockClient((request) async {
          return http.Response(
            jsonEncode({
              'data': [editorBrand.toJson()],
            }),
            200,
          );
        }),
      );

      await tester.pumpWidget(
        MaterialApp(
          home: SchedulePostScreen(
            service: service,
            initialBrandId: 40,
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(
        find.text('You do not have permission to create posts for this brand.'),
        findsOneWidget,
      );
      final confirmButton = tester.widget<FilledButton>(
        find.widgetWithText(FilledButton, 'Confirm Schedule'),
      );
      expect(confirmButton.onPressed, isNull);

      final approvalSwitch = tester.widget<SwitchListTile>(
        find.byType(SwitchListTile),
      );
      expect(approvalSwitch.onChanged, isNotNull);
    });
  });
}
