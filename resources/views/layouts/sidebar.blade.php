<style>
.sidebar-main .nav-sidebar .nav-link > span { min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sidebar-main .nav-sidebar .nav-link > i { flex-shrink: 0; }
.sidebar-main .nav-sidebar .nav-item-header > div { white-space: nowrap; }
</style>
<!-- Sidebar header -->
			<div class="sidebar-section bg-black bg-opacity-10 border-bottom border-bottom-white border-opacity-10">
				<div class="sidebar-logo d-flex justify-content-center align-items-center">
					<a href="index.html" class="d-inline-flex align-items-center py-2">
						<img src="/assets/images/logo_icon.svg" class="sidebar-logo-icon" alt="">
						<img src="/assets/images/logo_text_light.svg" class="sidebar-resize-hide ms-3" height="14" alt="">
					</a>

					<div class="sidebar-resize-hide ms-auto">
						<button type="button" class="btn btn-flat-white btn-icon btn-sm rounded-pill border-transparent sidebar-control sidebar-main-resize d-none d-lg-inline-flex">
							<i class="ph-arrows-left-right"></i>
						</button>

						<button type="button" class="btn btn-flat-white btn-icon btn-sm rounded-pill border-transparent sidebar-mobile-main-toggle d-lg-none">
							<i class="ph-x"></i>
						</button>
					</div>
				</div>
			</div>
			<!-- /sidebar header -->


			<!-- Sidebar content -->
			<div class="sidebar-content">

				<!-- Customers -->
				<div class="sidebar-section sidebar-resize-hide dropdown mx-2">
					<a href="#" class="btn btn-link text-body text-start lh-1 dropdown-toggle p-2 my-1 w-100" data-bs-toggle="dropdown" data-color-theme="dark">
						<div class="hstack gap-2 flex-grow-1 my-1">
                            @if(isset(Auth::user()->avatar))
							<img src="/{{ Auth::user()->avatar }}" class="w-32px h-32px rounded-pill" alt="">
                            @else
							<img src="/assets/images/brands/shell.svg" class="w-32px h-32px" alt="">
                            @endif
							<div class="me-auto">
								<div class="fs-sm text-white opacity-75 mb-1">{{ auth()->user()->roles()->first()->name ?? '' }}</div>
								<div class="fw-semibold">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</div>
							</div>
						</div>
					</a>

					<div class="dropdown-menu w-100">

										<!-- Thông tin User -->
					<div class="p-4 border-b border-gray-700 items-center">

						<div>
							<div class="font-semibold">{{ auth()->user()->name }}</div>
							<div class="text-sm text-gray-400">{{ auth()->user()->email }}</div>
							<div class="text-xs text-gray-500">
								@if(auth()->user()->roles->isNotEmpty())
									{{ auth()->user()->roles->pluck('name')->join(', ') }}
								@else
									No Role
								@endif
							</div>
						</div>

                        <a href="{{ route('profile.edit') }}" class="btn btn-primary btn-sm mt-2">Profile</a>

						<form method="POST" action="{{ route('logout') }}" class="mt-2">
							@csrf
							<button class="w-full bg-red-600 px-4 py-2 rounded hover:bg-red-700">
								{{ __('menu.logout') }}
							</button>
						</form>

					</div>

					<!-- Role Switcher -->
					@if(auth()->user()->roles->count() > 1)
					<div class="p-3 border-t border-gray-700">
						<div class="text-xs font-semibold mb-2 text-gray-400">CHỌN VAI TRÒ</div>
						<div class="d-flex flex-wrap gap-2">
							@foreach(auth()->user()->roles as $role)
								@php
									$roleName = strtolower((string) $role->name);
									$isActive = session('active_role') === $role->name ||
										(session()->missing('active_role') && auth()->user()->roles->first()->name === $role->name);
									$roleLabel = match ($roleName) {
										'account', 'accountant', 'accounting' => 'Kế toán',
										'package' => 'Đóng hàng',
										'warehouse' => 'Kho',
										'manager_shipper' => 'Điều phối ship',
										default => ucfirst($role->name),
									};
								@endphp
								<form action="{{ route('role.switch', $role->name) }}" method="POST" class="inline-block">
									@csrf
									<button type="submit"
										class="btn btn-sm {{ $isActive ? 'btn-primary' : 'btn-outline-secondary' }}"
										title="Chuyển sang vai trò {{ $role->name }}">
										{{ $roleLabel }}
									</button>
								</form>
							@endforeach
						</div>
					</div>
					@endif

					</div>
				</div>
				<!-- /customers -->

				<!-- Main navigation -->
				<div class="sidebar-section">
					<ul class="nav nav-sidebar" data-nav-type="accordion">

						<!-- Tổng quan -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Tổng quan</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('dashboard') }}" class="nav-link{{ request()->routeIs('dashboard') ? ' active' : '' }}">
								<i class="ph-house"></i>
								<span>{{ __('menu.dashboard') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('media.index') }}" class="nav-link{{ request()->routeIs('media.*') ? ' active' : '' }}">
								<i class="ph-images"></i>
								<span>{{ __('menu.media') }}</span>
							</a>
						</li>

                        @if(auth()->user()->hasRole(['admin','sale','leader','leader_sale','sale_manager','manager','manager_sale','account','accountant','accounting','director','ceo']))
                        <li class="nav-item nav-item-submenu{{ request()->routeIs('customer-debt.*') ? ' nav-item-expanded nav-item-open' : '' }}">
                            <a href="#" class="nav-link"><i class="ph-wallet"></i><span>Công nợ</span></a>
                            <ul class="nav-group-sub collapse{{ request()->routeIs('customer-debt.*') ? ' show' : '' }}">
                                <li class="nav-item"><a href="{{ route('customer-debt.index') }}" class="nav-link{{ request()->routeIs('customer-debt.index') ? ' active' : '' }}">Công nợ & cảnh báo đơn</a></li>
                                @if(auth()->user()->isAdmin())
                                    <li class="nav-item">
                                        <a href="{{ route('customer-debt.report') }}" class="nav-link{{ request()->routeIs('customer-debt.report*') ? ' active' : '' }}">
                                            Báo cáo công nợ
                                            @if(($periodicDebtMenuCount ?? 0) > 0)
                                                <span class="badge rounded-pill bg-danger ms-auto flex-shrink-0" title="Khách đến hạn lập đề nghị thanh toán" aria-label="{{ $periodicDebtMenuCount }} khách đến hạn lập đề nghị thanh toán">{{ number_format($periodicDebtMenuCount, 0, ',', '.') }}</span>
                                            @endif
                                        </a>
                                    </li>
                                @endif
                                @if(auth()->user()->hasRole(['admin','account','accountant','accounting','director','ceo']))<li class="nav-item"><a href="{{ route('customer-debt.negotiation') }}" class="nav-link{{ request()->routeIs('customer-debt.negotiation') ? ' active' : '' }}">Đàm phán công nợ</a></li>@endif
                                @if(auth()->user()->hasRole(['admin','account','accountant','accounting','director','ceo']))
                                    <li class="nav-item"><a href="{{ route('customer-debt.suppliers.index') }}" class="nav-link{{ request()->routeIs('customer-debt.suppliers.*') ? ' active' : '' }}">Nhà cung cấp</a></li>
                                @endif
                                @if(auth()->user()->canManageCustomerDebt())
                                    <li class="nav-item"><a href="{{ route('customer-debt.notes.index') }}" class="nav-link{{ request()->routeIs('customer-debt.notes.*') ? ' active' : '' }}"><i class="ph-note-pencil"></i> Ghi chú</a></li>
                                @endif
                                @if(auth()->user()->canManageCustomerDebt())<li class="nav-item"><a href="{{ route('customer-debt.sheet-opening.index') }}" class="nav-link{{ request()->routeIs('customer-debt.sheet-opening.*') ? ' active' : '' }}">Đồng bộ Google Sheet</a></li>@endif
                                @if(auth()->user()->hasRole(['admin','account','accountant','accounting','director','ceo']))<li class="nav-item"><a href="{{ route('customer-debt.payments') }}" class="nav-link{{ request()->routeIs('customer-debt.payments*') ? ' active' : '' }}">Thanh toán</a></li>@endif
                            </ul>
                        </li>
                        @endif

                        @include('layouts.partials.task-sidebar-menu', ['taskNavList'=>true, 'taskNavExcludedRoutes'=>['users.index','roles.index','permissions.index','approval-workflows.index']])

						<!-- Đơn hàng -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Đơn hàng</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('orders.index') }}" class="nav-link{{ request()->routeIs('orders.*') ? ' active' : '' }}">
								<i class="ph-shopping-cart"></i>
								<span>Đơn hàng</span>
							</a>
						</li>
					<li class="nav-item">
						<a href="{{ (auth()->user()?->isAdmin() || auth()->user()?->isSalesFlowRole() || auth()->user()?->hasPermission('orders.monitoring')) ? route('pages.my_orders.monitoring', ['tab' => 'drafts']) : route('pages.my_order_drafts') }}" class="nav-link{{ request()->routeIs('pages.my_order_drafts*') ? ' active' : '' }}">
							<i class="ph-textbox"></i>
							<span>Đơn nháp</span>
						</a>
					</li>
						@if(auth()->user()?->hasRole('admin'))
                        <li class="nav-item">
                            <a href="{{ route('approval-workflows.index') }}" class="nav-link{{ request()->routeIs('approval-workflows.*') ? ' active' : '' }}" title="Luồng duyệt đơn hàng">
                                <i class="ph-git-branch"></i>
                                <span>Luồng duyệt đơn hàng</span>
                            </a>
                        </li>
                        <li class="nav-item"><a href="{{ route('admin.order-templates.index') }}" class="nav-link{{ request()->routeIs('admin.order-templates.*') ? ' active' : '' }}"><i class="ph-bookmark-simple"></i><span>Đơn hàng mẫu toàn bộ sale</span></a></li>
                        <li class="nav-item"><a href="{{ route('admin.sheet-order-import.index') }}" class="nav-link{{ request()->routeIs('admin.sheet-order-import.*') ? ' active' : '' }}"><i class="ph-download-simple"></i><span>Import Đơn</span></a></li>
                        <li class="nav-item">
							<a href="{{ route('admin.text-order-import.index') }}" class="nav-link{{ request()->routeIs('admin.text-order-import.*') ? ' active' : '' }}">
								<i class="ph-textbox"></i>
								<span>Nhập đơn text</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.daily-rebuild.index') }}" class="nav-link{{ request()->routeIs('admin.daily-rebuild.*') ? ' active' : '' }}">
								<i class="ph-arrow-counter-clockwise"></i>
								<span>Làm lại theo ngày</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.imported-sales-orders.index') }}" class="nav-link{{ request()->routeIs('admin.imported-sales-orders.*') ? ' active' : '' }}">
								<i class="ph-clipboard-text"></i>
								<span>Hoàn chỉnh đơn cũ</span>
							</a>
						</li>
						@endif
						<li class="nav-item">
							<a href="{{ route('order-returns.index') }}" class="nav-link{{ request()->routeIs('order-returns.*') ? ' active' : '' }}">
								<i class="ph-arrow-fat-lines-left"></i>
								<span>{{ __('menu.order_returns') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.order-schedule-runs.index') }}" class="nav-link{{ request()->routeIs('admin.order-schedule-runs.*') ? ' active' : '' }}">
								<i class="ph-calendar-check"></i>
								<span>Đơn tự động</span>
							</a>
						</li>
@if(auth()->user()?->isAdmin())
<li class="nav-item">
								<a href="{{ route('admin.order-activity.index') }}" class="nav-link{{ request()->routeIs('admin.order-activity.*') ? ' active' : '' }}">
									<i class="ph-clock-counter-clockwise"></i>
									<span>Lịch sử đơn hàng</span>
								</a>
							</li>
@endif
@if(auth()->user()?->isAdmin())
<li class="nav-item">
							<a href="{{ route('admin.order-fee-types.index') }}" class="nav-link{{ request()->routeIs('admin.order-fee-types.*') ? ' active' : '' }}">
								<i class="ph-receipt"></i>
								<span>Loại phí đơn hàng</span>
							</a>
						</li>
@endif
						@if(auth()->user()?->isAdmin())
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Tài chính</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
                        <li class="nav-item">
                            <a href="{{ route('customer-debt.payment-requests') }}" class="nav-link{{ request()->routeIs('customer-debt.payment-requests') ? ' active' : '' }}">
                                <i class="ph-receipt"></i><span>Đề nghị Thanh toán, Thu</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('admin.accounting.assets.index') }}" class="nav-link{{ request()->routeIs('admin.accounting.assets.*') && ! request()->routeIs('admin.accounting.assets.report') ? ' active' : '' }}">
                                <i class="ph-package"></i><span>Quản lý tài sản</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('admin.accounting.assets.report') }}" class="nav-link{{ request()->routeIs('admin.accounting.assets.report') ? ' active' : '' }}">
                                <i class="ph-chart-bar"></i><span>Báo cáo tài sản</span>
                            </a>
                        </li>
						<li class="nav-item">
							<a href="{{ route('admin.accounting.cashflow') }}" class="nav-link{{ request()->routeIs('admin.accounting.cashflow') || request()->routeIs('admin.accounting.cashflow.*') || request()->routeIs('admin.accounting.refresh-history') ? ' active' : '' }}">
								<i class="ph-currency-circle-dollar"></i>
								<span>Thu/chi</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.accounting.transactions.create') }}" class="nav-link{{ request()->routeIs('admin.accounting.transactions.*') ? ' active' : '' }}">
								<i class="ph-plus-circle"></i>
								<span>Tạo giao dịch</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.accounting.finance-requests.index') }}" class="nav-link{{ request()->routeIs('admin.accounting.finance-requests.*') ? ' active' : '' }}">
								<i class="ph-file-text"></i>
								<span>Phiếu yêu cầu</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.accounting.financial-reports') }}" class="nav-link{{ request()->routeIs('admin.accounting.financial-reports') ? ' active' : '' }}">
								<i class="ph-chart-line-up"></i>
								<span>Báo cáo tài chính</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.accounting.accounts.index') }}" class="nav-link{{ request()->routeIs('admin.accounting.accounts.*') ? ' active' : '' }}">
								<i class="ph-wallet"></i>
								<span>Tài khoản</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.accounting.transaction-categories.index') }}" class="nav-link{{ request()->routeIs('admin.accounting.transaction-categories.*') ? ' active' : '' }}">
								<i class="ph-tree-structure"></i>
								<span>Danh mục giao dịch</span>
							</a>
						</li>
						@elseif(auth()->user()?->hasRole('account') || auth()->user()?->hasRole('accountant') || auth()->user()?->hasRole('accounting'))
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Kế toán</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('accounting.dashboard') }}" class="nav-link{{ request()->routeIs('accounting.dashboard') ? ' active' : '' }}">
								<i class="ph-currency-circle-dollar"></i>
								<span>Dashboard Kế toán</span>
							</a>
						</li>
						@endif



<!-- Khách hàng -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Khách hàng</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('customers.index') }}" class="nav-link{{ request()->routeIs('customers.*') ? ' active' : '' }}">
								<i class="ph-users"></i>
								<span>{{ __('menu.customers') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('customertype.index') }}" class="nav-link{{ request()->routeIs('customertype.*') ? ' active' : '' }}">
								<i class="ph-tag"></i>
								<span>{{ __('menu.customer_type') }}</span>
							</a>
						</li>
						@if(auth()->user()?->isAdmin())
						<li class="nav-item">
							<a href="{{ route('admin.customer-print-templates.edit') }}" class="nav-link{{ request()->routeIs('admin.customer-print-templates.*') ? ' active' : '' }}">
								<i class="ph-printer"></i>
								<span>Mẫu in khách hàng</span>
							</a>
						</li>
						@endif
						<li class="nav-item">
							<a href="{{ route('customers.addresses.list') }}" class="nav-link">
								<i class="ph-map-pin-simple-area"></i>
								<span>{{ __('menu.customer_address') }}</span>
							</a>
						</li>

						<!-- Sản phẩm & Danh mục -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Sản phẩm</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('products.index') }}" class="nav-link{{ (request()->routeIs('products.*') && !request()->routeIs('products.cutting-ratios.*')) ? ' active' : '' }}">
								<i class="ph-package"></i>
								<span>{{ __('menu.products') }}</span>
							</a>
						</li>
                        @can('viewAny', \App\Models\Product::class)
                        <li class="nav-item">
                            <a href="{{ route('products.cutting-ratios.index') }}" class="nav-link{{ request()->routeIs('products.cutting-ratios.*') ? ' active' : '' }}">
                                <i class="ph-scissors"></i><span>Bảng tỷ lệ pha lóc</span>
                            </a>
                        </li>
                        @endcan
						<li class="nav-item">
							<a href="{{ route('product-variants.index') }}" class="nav-link{{ request()->routeIs('product-variants.*') ? ' active' : '' }}">
								<i class="ph-circles-four"></i>
								<span>{{ __('menu.product_variants') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('categories.index') }}" class="nav-link{{ request()->routeIs('categories.*') ? ' active' : '' }}">
								<i class="ph-folder-open"></i>
								<span>{{ __('menu.categories') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.brands.index') }}" class="nav-link{{ request()->routeIs('admin.brands.*') ? ' active' : '' }}">
								<i class="ph-seal-check"></i>
								<span>{{ __('menu.brands') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.suppliers.index') }}" class="nav-link{{ request()->routeIs('admin.suppliers.*') ? ' active' : '' }}">
								<i class="ph-factory"></i>
								<span>Nhà cung cấp</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('warehouse.supplier-prices.index') }}" class="nav-link{{ request()->routeIs('warehouse.supplier-prices.*') ? ' active' : '' }}">
								<i class="ph-currency-circle-dollar"></i>
								<span>Bảng giá thu mua</span>
							</a>
						</li>

						<!-- Kho hàng -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Kho hàng</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('warehouses.index') }}" class="nav-link{{ request()->routeIs('warehouses.*') ? ' active' : '' }}">
								<i class="ph-storefront"></i>
								<span>Quản trị kho</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('inventory-reservations.index') }}" class="nav-link{{ request()->routeIs('inventory-reservations.*') ? ' active' : '' }}">
								<i class="ph-calendar-check"></i>
								<span>Đặt chỗ tồn kho</span>
							</a>
						</li>

						<li class="nav-item">
							<a href="{{ route('inventory-documents.index') }}" class="nav-link{{ request()->routeIs('inventory-documents.*') ? ' active' : '' }}">
								<i class="ph-files"></i>
								<span>Nhập xuất kho</span>
							</a>
						</li>
						@if(auth()->user()?->isAdmin())
                        <li class="nav-item"><a class="nav-link" href="{{ route('sale-returns.index') }}"><i class="ph-arrow-u-up-left"></i><span>Hoàn trả từ sale</span></a></li>
                        <li class="nav-item"><a href="{{ route('shipper.manage-assignments') }}" class="nav-link{{ request()->routeIs('shipper.manage-assignments*') ? ' active' : '' }}"><i class="ph-path"></i><span>Quản lý lộ trình giao hàng</span></a></li>
                        <li class="nav-item"><a href="{{ route('admin.order-transfers') }}" class="nav-link{{ request()->routeIs('admin.order-transfers*') ? ' active' : '' }}"><i class="ph-truck"></i><span>Quản lý điều chuyển</span></a></li>
                        <li class="nav-item"><a href="{{ route('admin.shipper-holdings.index') }}" class="nav-link"><i class="ph-package"></i><span>Xử lý hàng ở tài xế</span></a></li>
                        @endif
                        <li class="nav-item">
							<a href="{{ route('admin.warehouse-dispatch-slips.index') }}" class="nav-link{{ request()->routeIs('admin.warehouse-dispatch-slips.*') ? ' active' : '' }}">
								<i class="ph-file-text"></i>
								<span>Phiếu xuất kho tổng</span>
							</a>
						</li>

						@if(auth()->user()?->isAdmin())
						<li class="nav-item">
							<a href="{{ route('admin.google-sheet-inventory-reset.index') }}" class="nav-link{{ request()->routeIs('admin.google-sheet-inventory-reset.*') ? ' active' : '' }}">
								<i class="ph-arrow-counter-clockwise"></i>
								<span>Đặt lại tồn kho</span>
							</a>
						</li>
						@endif
						<li class="nav-item">
							<a href="{{ route('inventories.index') }}" class="nav-link{{ request()->routeIs('inventories.*') ? ' active' : '' }}">
								<i class="ph-chart-bar"></i>
								<span>Báo cáo tồn kho</span>
							</a>
						</li>
<!-- Nhà xe -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Vận chuyển</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.truck-brands.index') }}" class="nav-link{{ request()->routeIs('admin.truck-brands.*') ? ' active' : '' }}">
								<i class="ph-buildings"></i>
								<span>Đơn vị nhà xe</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.truck-stations.index') }}" class="nav-link{{ request()->routeIs('admin.truck-stations.*') ? ' active' : '' }}">
								<i class="ph-map-pin"></i>
								<span>Trạm nhà xe</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.truck-routes.index') }}" class="nav-link{{ request()->routeIs('admin.truck-routes.*') ? ' active' : '' }}">
								<i class="ph-path"></i>
								<span>Tuyến nhà xe</span>
							</a>
						</li>

						@if(auth()->user()?->isAdmin())
<li class="nav-item">
                            <a href="{{ route('admin.shipper-holdings.index') }}" class="nav-link{{ request()->routeIs('admin.shipper-holdings.*') ? ' active' : '' }}"><i class="ph-truck"></i><span>Đơn shipper giữ</span></a>
                        </li>
@endif
<!-- Nội dung & CMS -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Nội dung</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.posts.index') }}" class="nav-link{{ request()->routeIs('admin.posts.*') ? ' active' : '' }}">
								<i class="ph-article"></i>
								<span>{{ __('menu.blog') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.pages.index') }}" class="nav-link{{ request()->routeIs('admin.pages.*') ? ' active' : '' }}">
								<i class="ph-file-text"></i>
								<span>{{ __('menu.pages') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.hoang-long-profile.edit') }}" class="nav-link{{ request()->routeIs('admin.hoang-long-profile.*') ? ' active' : '' }}">
								<i class="ph-buildings"></i>
								<span>Hồ sơ công ty</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('admin.post-categories.index') }}" class="nav-link{{ request()->routeIs('admin.post-categories.*') ? ' active' : '' }}">
								<i class="ph-folder-notch-open"></i>
								<span>Danh mục bài viết</span>
							</a>
						</li>

                        @if(auth()->user()?->hasRole('admin'))
                        <li class="nav-item-header"><div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Quản lý quy trình</div></li>
                        <li class="nav-item"><a href="{{ route('process-management.index') }}" class="nav-link {{ request()->routeIs('process-management.index')?'active':'' }}"><i class="ph-flow-arrow"></i><span>Thiết kế quy trình</span></a></li>
                        <li class="nav-item"><a href="{{ route('process-management.runs') }}" class="nav-link {{ request()->routeIs('process-management.runs')?'active':'' }}"><i class="ph-list-checks"></i><span>Luồng đang xử lý</span></a></li>
                        <li class="nav-item"><a href="{{ route('shipping-expenses.index') }}" class="nav-link {{ request()->routeIs('shipping-expenses.*')?'active':'' }}"><i class="ph-truck"></i><span>Hồ sơ chi phí ship</span></a></li>
                        @endif
						<!-- Hệ thống -->
						<li class="nav-item-header">
							<div class="text-uppercase fs-sm lh-sm opacity-50 sidebar-resize-hide">Hệ thống</div>
							<i class="ph-dots-three sidebar-resize-show"></i>
						</li>
						<li class="nav-item">
							<a href="{{ route('users.index') }}" class="nav-link{{ request()->routeIs('users.*') ? ' active' : '' }}">
								<i class="ph-user-gear"></i>
								<span>Người dùng</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('roles.index') }}" class="nav-link{{ request()->routeIs('roles.*') ? ' active' : '' }}">
								<i class="ph-shield-star"></i>
								<span>{{ __('menu.roles') }}</span>
							</a>
						</li>
						@if(auth()->user()?->isAdmin())

                        <li class="nav-item">
							<a href="{{ route('admin.notifications.index') }}" class="nav-link{{ request()->routeIs('admin.notifications.*') ? ' active' : '' }}">
								<i class="ph-bell-ringing"></i>
								<span>Thông báo</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('layouts.index') }}" class="nav-link{{ request()->routeIs('layouts.*') ? ' active' : '' }}">
								<i class="ph-layout"></i>
								<span>Giao diện</span>
							</a>
						</li>
						@endif
						<li class="nav-item">
							<a href="{{ route('permissions.index') }}" class="nav-link{{ request()->routeIs('permissions.*') ? ' active' : '' }}">
								<i class="ph-lock-key"></i>
								<span>{{ __('menu.permissions') }}</span>
							</a>
						</li>
						<li class="nav-item">
							<a href="{{ route('teams.index') }}" class="nav-link{{ request()->routeIs('teams.*') ? ' active' : '' }}">
								<i class="ph-users-three"></i>
								<span>Nhóm nhân sự</span>
							</a>
						</li>
						@if(auth()->user()?->isAdmin())
						<li class="nav-item">
							<a href="{{ route('admin.organization-units.index') }}" class="nav-link{{ request()->routeIs('admin.organization-units.*') ? ' active' : '' }}">
								<i class="ph-buildings"></i>
								<span>Khối & phòng ban</span>
							</a>
						</li>
						@endif
						<li class="nav-item">
							<a href="{{ route('provinces.index') }}" class="nav-link{{ request()->routeIs('provinces.*') ? ' active' : '' }}">
								<i class="ph-map-trifold"></i>
								<span>Tỉnh thành / Xã phường</span>
							</a>
						</li>
						@if(auth()->user()?->isAdmin())
<li class="nav-item">
							<a href="{{ route('admin.settings.index') }}" class="nav-link{{ request()->routeIs('admin.settings.index') ? ' active' : '' }}">
								<i class="ph-gear"></i>
								<span>{{ __('menu.settings') }}</span>
							</a>
						</li>
                        @endif
@if(auth()->user()?->hasRole('admin'))
<li class="nav-item"><a href="{{ route('admin.login-notice.edit') }}" class="nav-link{{ request()->routeIs('admin.login-notice.*') ? ' active' : '' }}"><i class="ph-megaphone"></i><span>Thông báo đăng nhập</span></a></li>
<li class="nav-item"><a href="{{ route('admin.environment.edit') }}" class="nav-link{{ request()->routeIs('admin.environment.*') ? ' active' : '' }}"><i class="ph-file-code"></i><span>Cấu hình .env</span></a></li>
<li class="nav-item"><a href="{{ route('admin.backups.index') }}" class="nav-link{{ request()->routeIs('admin.backups.index') ? ' active' : '' }}"><i class="ph-cloud-arrow-up"></i><span>Sao lưu</span></a></li>
<li class="nav-item"><a href="{{ route('admin.backups.replica.index') }}" class="nav-link{{ request()->routeIs('admin.backups.replica.*') ? ' active' : '' }}"><i class="ph-arrows-clockwise"></i><span>Đồng bộ sao lưu</span></a></li>
<li class="nav-item"><a href="{{ route('admin.backups.restore') }}" class="nav-link{{ request()->routeIs('admin.backups.restore') ? ' active' : '' }}"><i class="ph-cloud-arrow-down"></i><span>Phục hồi</span></a></li>
@endif
<li class="nav-item">
							<a href="{{ route('admin.settings.reset-data.index') }}" class="nav-link{{ request()->routeIs('admin.settings.reset-data.*') ? ' active' : '' }}">
								<i class="ph-database"></i>
								<span>Đặt lại dữ liệu</span>
							</a>
						</li>

					</ul>
					 <!-- Logout -->
					<div class="p-4 border-t border-gray-700">

					</div>

				</div>
				<!-- /main navigation -->

			</div>
			<!-- /sidebar content -->
