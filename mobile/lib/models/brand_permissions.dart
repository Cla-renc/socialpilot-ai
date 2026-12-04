/// Centralized brand permission model matching the backend `BrandResource`
/// authorization contract.
///
/// All 13 backend permission keys default to `false` (fail-closed) when
/// missing, `null`, or of an unexpected type.
class BrandPermissions {
  const BrandPermissions({
    this.viewBrand = false,
    this.editBrand = false,
    this.manageBrandSettings = false,
    this.deleteBrand = false,
    this.manageBrandMembers = false,
    this.viewPosts = false,
    this.createPosts = false,
    this.viewContentDrafts = false,
    this.createContentDrafts = false,
    this.editContentDrafts = false,
    this.deleteContentDrafts = false,
    this.requestApproval = false,
    this.approveContent = false,
  });

  /// Fail-closed empty permission set where all permissions are `false`.
  static const BrandPermissions empty = BrandPermissions();

  /// All 13 backend permission keys in the `BrandResource` contract.
  static const List<String> contractKeys = <String>[
    'view_brand',
    'edit_brand',
    'manage_brand_settings',
    'delete_brand',
    'manage_brand_members',
    'view_posts',
    'create_posts',
    'view_content_drafts',
    'create_content_drafts',
    'edit_content_drafts',
    'delete_content_drafts',
    'request_approval',
    'approve_content',
  ];

  final bool viewBrand;
  final bool editBrand;
  final bool manageBrandSettings;
  final bool deleteBrand;
  final bool manageBrandMembers;
  final bool viewPosts;
  final bool createPosts;
  final bool viewContentDrafts;
  final bool createContentDrafts;
  final bool editContentDrafts;
  final bool deleteContentDrafts;
  final bool requestApproval;
  final bool approveContent;

  /// Parses backend `permissions` JSON safely.
  ///
  /// Missing, `null`, or non-boolean values (e.g. `"true"`, `1`, `[]`, `{}`)
  /// fail closed to `false`.
  factory BrandPermissions.fromJson(dynamic json) {
    if (json is! Map) {
      return BrandPermissions.empty;
    }
    return BrandPermissions(
      viewBrand: _parseStrictBool(json['view_brand']),
      editBrand: _parseStrictBool(json['edit_brand']),
      manageBrandSettings: _parseStrictBool(json['manage_brand_settings']),
      deleteBrand: _parseStrictBool(json['delete_brand']),
      manageBrandMembers: _parseStrictBool(json['manage_brand_members']),
      viewPosts: _parseStrictBool(json['view_posts']),
      createPosts: _parseStrictBool(json['create_posts']),
      viewContentDrafts: _parseStrictBool(json['view_content_drafts']),
      createContentDrafts: _parseStrictBool(json['create_content_drafts']),
      editContentDrafts: _parseStrictBool(json['edit_content_drafts']),
      deleteContentDrafts: _parseStrictBool(json['delete_content_drafts']),
      requestApproval: _parseStrictBool(json['request_approval']),
      approveContent: _parseStrictBool(json['approve_content']),
    );
  }

  static bool _parseStrictBool(dynamic value) => value is bool && value;

  Map<String, bool> toJson() => <String, bool>{
        'view_brand': viewBrand,
        'edit_brand': editBrand,
        'manage_brand_settings': manageBrandSettings,
        'delete_brand': deleteBrand,
        'manage_brand_members': manageBrandMembers,
        'view_posts': viewPosts,
        'create_posts': createPosts,
        'view_content_drafts': viewContentDrafts,
        'create_content_drafts': createContentDrafts,
        'edit_content_drafts': editContentDrafts,
        'delete_content_drafts': deleteContentDrafts,
        'request_approval': requestApproval,
        'approve_content': approveContent,
      };

  @override
  bool operator ==(Object other) {
    if (identical(this, other)) return true;
    return other is BrandPermissions &&
        other.viewBrand == viewBrand &&
        other.editBrand == editBrand &&
        other.manageBrandSettings == manageBrandSettings &&
        other.deleteBrand == deleteBrand &&
        other.manageBrandMembers == manageBrandMembers &&
        other.viewPosts == viewPosts &&
        other.createPosts == createPosts &&
        other.viewContentDrafts == viewContentDrafts &&
        other.createContentDrafts == createContentDrafts &&
        other.editContentDrafts == editContentDrafts &&
        other.deleteContentDrafts == deleteContentDrafts &&
        other.requestApproval == requestApproval &&
        other.approveContent == approveContent;
  }

  @override
  int get hashCode => Object.hash(
        viewBrand,
        editBrand,
        manageBrandSettings,
        deleteBrand,
        manageBrandMembers,
        viewPosts,
        createPosts,
        viewContentDrafts,
        createContentDrafts,
        editContentDrafts,
        deleteContentDrafts,
        requestApproval,
        approveContent,
      );
}
