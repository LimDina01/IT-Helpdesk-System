@extends('portal.layout')

@section('title', 'System Administration - Users & Roles')

@section('content')
<div x-data="{
    roleModal: false,
    createUserModal: false,
    createTmaModal: false,
    editUserModal: false,
    search: '{{ addslashes($search ?? '') }}',
    targetUser: {},
    userRoles: [],
    isTargetStaff: false,
    candidates: {{ $candidatesJson->toJson() }},
    
    // Edit Modal Line Manager Picker State
    editManagerSearch: '',
    editManagerDropdownOpen: false,
    editManagerScope: 'same',

    // Create Modal Line Manager Picker State
    createDeptId: '',
    createBranchId: '',
    createManagerId: '',
    createManagerSearch: '',
    createManagerDropdownOpen: false,
    createManagerScope: 'same',

    editForm: {
        id: '',
        name: '',
        email: '',
        employee_code: '',
        department_id: '',
        branch_id: '',
        line_manager_user_id: '',
        phone: '',
        telegram_username: '',
        telegram_id: '',
        is_active: true,
        can_access_portal: false,
        roles: [],
        tma_role: ''
    },
    editApproverBadges: [],

    init() {
        this.$watch('editUserModal || createUserModal || createTmaModal || roleModal', val => {
            document.body.classList.toggle('overflow-hidden', val);
        });
    },

    getFilteredManagers(search, deptId, branchId, scopeMode, excludeUserId = null) {
        let q = (search || '').toLowerCase().trim();
        let list = this.candidates.filter(c => !excludeUserId || c.id !== excludeUserId);

        if (scopeMode === 'same' && (deptId || branchId)) {
            list = list.filter(c => 
                (deptId && c.dept_id == deptId) || 
                (branchId && c.branch_id == branchId)
            );
        }

        if (q) {
            list = list.filter(c => 
                (c.name && c.name.toLowerCase().includes(q)) ||
                (c.email && c.email.toLowerCase().includes(q)) ||
                (c.employee_code && c.employee_code.toLowerCase().includes(q)) ||
                (c.dept_name && c.dept_name.toLowerCase().includes(q)) ||
                (c.dept_code && c.dept_code.toLowerCase().includes(q)) ||
                (c.branch_name && c.branch_name.toLowerCase().includes(q)) ||
                (c.roles && c.roles.toLowerCase().includes(q))
            );
        }

        return [...list].sort((a, b) => {
            let scoreA = (branchId && a.branch_id == branchId ? 3 : 0) + (deptId && a.dept_id == deptId ? 2 : 0);
            let scoreB = (branchId && b.branch_id == branchId ? 3 : 0) + (deptId && b.dept_id == deptId ? 2 : 0);
            if (scoreB !== scoreA) return scoreB - scoreA;
            return a.name.localeCompare(b.name);
        });
    },

    getSameCount(deptId, branchId, excludeUserId = null) {
        if (!deptId && !branchId) return 0;
        return this.candidates.filter(c => 
            (!excludeUserId || c.id !== excludeUserId) && 
            ((deptId && c.dept_id == deptId) || (branchId && c.branch_id == branchId))
        ).length;
    },

    getSelectedManager(managerId) {
        if (!managerId) return null;
        return this.candidates.find(c => c.id == managerId) || null;
    },

    openEditModal(u, isStaff, approverBadges = []) {
        this.targetUser = u;
        this.isTargetStaff = isStaff;
        this.editApproverBadges = Array.isArray(approverBadges) ? approverBadges : (approverBadges ? [approverBadges] : []);
        const reqRole = u.roles ? u.roles.find(r => r.name === 'requester') : null;
        this.editManagerSearch = '';
        this.editManagerDropdownOpen = false;
        this.editManagerScope = 'same';
        this.editForm = {
            id: u.id,
            name: u.name,
            email: u.email,
            employee_code: u.employee ? (u.employee.employee_code || '') : '',
            department_id: u.employee ? (u.employee.department_id || '') : '',
            branch_id: u.employee ? (u.employee.branch_id || '') : '',
            line_manager_user_id: u.employee ? (u.employee.line_manager_user_id || '') : '',
            phone: u.employee ? (u.employee.phone || '') : '',
            telegram_username: u.telegram_username || '',
            telegram_id: u.telegram_id || '',
            is_active: u.is_active ? 1 : 0,
            can_access_portal: u.can_access_portal ? 1 : 0,
            roles: u.roles ? u.roles.map(r => r.id) : [],
            tma_role: reqRole ? reqRole.id : ''
        };
        this.editUserModal = true;
    },

    openCreateTmaModal() {
        this.createDeptId = '{{ $departments->first()?->id ?? "" }}';
        this.createBranchId = '{{ $branches->first()?->id ?? "" }}';
        this.createManagerId = '';
        this.createManagerSearch = '';
        this.createManagerDropdownOpen = false;
        this.createManagerScope = 'same';
        this.createTmaModal = true;
    }
}" class="space-y-6">

    <!-- Top Admin Header -->
    <div class="bg-white rounded-3xl p-6 border border-slate-200/80 shadow-xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <div class="text-xs text-indigo-600 font-extrabold uppercase tracking-wider">System Administration</div>
            <h1 class="text-xl sm:text-2xl font-black text-slate-900 mt-1">Staff Roster & User Management</h1>
            <p class="text-xs text-slate-500 mt-0.5">Manage Web Portal IT technical staff as well as company employees and department approvers for Telegram Mini App.</p>
        </div>

        <!-- 2 Distinct Creation Actions -->
        <div class="flex flex-wrap items-center gap-2 self-start sm:self-auto">
            <button type="button" @click="createUserModal = true" class="bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs px-3.5 py-2.5 rounded-xl shadow-xs transition flex items-center space-x-1.5">
                <span>🛠️</span>
                <span>Add IT Staff User</span>
            </button>
            <button type="button" @click="openCreateTmaModal()" class="bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs px-3.5 py-2.5 rounded-xl shadow-xs transition flex items-center space-x-1.5 cursor-pointer">
                <span>📱</span>
                <span>Add TMA Employee</span>
            </button>
        </div>
    </div>

    <!-- Admin Navigation Tabs & Filter Pills & Live Search -->
    <div class="space-y-3">
        <!-- Top Navigation -->
        <div class="flex items-center space-x-2 bg-slate-100 p-1 rounded-2xl text-xs font-semibold overflow-x-auto w-fit">
            <a href="{{ route('portal.admin.index') }}" wire:navigate class="text-slate-600 hover:text-slate-900 px-4 py-2 rounded-xl transition flex items-center space-x-1.5">
                <span>📁</span>
                <span>Categories & SLAs</span>
            </a>
            <a href="{{ route('portal.admin.holidays') }}" wire:navigate class="text-slate-600 hover:text-slate-900 px-4 py-2 rounded-xl transition flex items-center space-x-1.5">
                <span>📅</span>
                <span>Company Holidays</span>
            </a>
            <a href="{{ route('portal.admin.users') }}" wire:navigate class="bg-white text-indigo-600 shadow-xs px-4 py-2 rounded-xl transition flex items-center space-x-1.5">
                <span>👥</span>
                <span>Staff & User Roles</span>
            </a>
            <a href="{{ route('portal.admin.organization') }}" wire:navigate class="text-slate-600 hover:text-slate-900 px-4 py-2 rounded-xl transition flex items-center space-x-1.5">
                <span>🏢</span>
                <span>Departments & Branches</span>
            </a>
            <a href="{{ route('portal.admin.approvers') }}" wire:navigate class="text-slate-600 hover:text-slate-900 px-4 py-2 rounded-xl transition flex items-center space-x-1.5">
                <span>🗂️</span>
                <span>Approvers & Levels</span>
            </a>
        </div>

        <!-- Filter Pills & Search -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-1">
            <div class="flex items-center space-x-1.5 bg-slate-100 p-1 rounded-2xl text-xs font-semibold overflow-x-auto">
                <a href="{{ route('portal.admin.users', ['filter' => 'all']) }}" class="px-3.5 py-1.5 rounded-xl transition flex items-center space-x-1.5 {{ $filter === 'all' ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
                    <span>👥</span>
                    <span>All Accounts</span>
                    <span class="text-[10px] px-1.5 py-0.2 rounded-full {{ $filter === 'all' ? 'bg-indigo-50 text-indigo-600' : 'bg-slate-200 text-slate-600' }}">{{ $totalCount }}</span>
                </a>
                <a href="{{ route('portal.admin.users', ['filter' => 'portal']) }}" class="px-3.5 py-1.5 rounded-xl transition flex items-center space-x-1.5 {{ $filter === 'portal' ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
                    <span>🛠️</span>
                    <span>IT Staff Portal</span>
                    <span class="text-[10px] px-1.5 py-0.2 rounded-full {{ $filter === 'portal' ? 'bg-indigo-50 text-indigo-600' : 'bg-slate-200 text-slate-600' }}">{{ $staffCount }}</span>
                </a>
                <a href="{{ route('portal.admin.users', ['filter' => 'tma']) }}" class="px-3.5 py-1.5 rounded-xl transition flex items-center space-x-1.5 {{ $filter === 'tma' ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
                    <span>📱</span>
                    <span>TMA Requesters</span>
                    <span class="text-[10px] px-1.5 py-0.2 rounded-full {{ $filter === 'tma' ? 'bg-indigo-50 text-indigo-600' : 'bg-slate-200 text-slate-600' }}">{{ $tmaCount }}</span>
                </a>
            </div>

            <!-- Server Search Filter -->
            <form method="GET" action="{{ route('portal.admin.users') }}" class="flex items-center space-x-2 w-full sm:w-auto">
                @if($filter !== 'all')
                    <input type="hidden" name="filter" value="{{ $filter }}">
                @endif
                @if(isset($perPage) && $perPage != 25)
                    <input type="hidden" name="per_page" value="{{ $perPage }}">
                @endif
                <div class="relative w-full sm:w-72">
                    <input type="text"
                           name="search"
                           value="{{ $search ?? '' }}"
                           placeholder="Search name, email, code, dept... (Enter)"
                           class="w-full text-xs pl-8 pr-7 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 shadow-2xs">
                    <span class="absolute left-2.5 top-2.5 text-slate-400 text-xs">🔍</span>
                    @if(!empty($search))
                        <a href="{{ route('portal.admin.users', array_filter(['filter' => $filter !== 'all' ? $filter : null, 'per_page' => (isset($perPage) && $perPage != 25) ? $perPage : null])) }}" 
                           class="absolute right-2.5 top-2 text-xs text-slate-400 hover:text-slate-600 font-bold" title="Clear search">✕</a>
                    @endif
                </div>
                <button type="submit" class="bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-bold text-xs px-3 py-2 rounded-xl border border-indigo-200 transition cursor-pointer shrink-0">
                    Search
                </button>
            </form>
        </div>
    </div>

    <!-- Alert Messages -->
    @if(session('status'))
        <div class="bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold px-4 py-3 rounded-2xl flex items-center space-x-2">
            <span>✅</span>
            <span>{{ session('status') }}</span>
        </div>
    @endif

    @if($errors->any())
        <div class="bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold px-4 py-3 rounded-2xl flex items-center space-x-2">
            <span>⚠️</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <!-- Users Table Card -->
    <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-500 font-bold uppercase tracking-wider text-[10px] border-b border-slate-200">
                    <tr>
                        <th class="py-3 px-6">User / Employee</th>
                        <th class="py-3 px-4 min-w-[200px]">Department & Branch</th>
                        <th class="py-3 px-4">Telegram Linked</th>
                        <th class="py-3 px-4">Assigned Roles</th>
                        <th class="py-3 px-6 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($users as $user)
                        <tr class="hover:bg-slate-50/70 transition">
                            <td class="py-3.5 px-6 whitespace-nowrap">
                                <div class="flex items-center space-x-2">
                                    <div class="font-bold text-slate-900">{{ $user->name }}</div>
                                    @if($user->id === 1 || $user->email === 'admin@cbvh.com.kh')
                                        <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 border border-amber-200">Primary Admin</span>
                                    @endif
                                </div>
                                <div class="text-[10px] text-slate-400">
                                    {{ $user->email ?? 'No email' }}
                                    @if($user->employee && !$user->isItStaff())
                                        &bull; <span class="font-mono text-indigo-600 font-bold">{{ $user->employee->employee_code }}</span>
                                    @endif
                                </div>
                            </td>

                            <td class="py-3.5 px-4 whitespace-nowrap min-w-[200px]">
                                <div class="font-semibold text-slate-700">{{ $user->employee?->department?->name ?? 'Standalone IT Account' }}</div>
                                <div class="text-[10px] text-slate-400">
                                    {{ $user->employee?->branch?->name ?? 'Head Office' }}
                                    @if($user->employee?->lineManager)
                                        &bull; <span class="text-indigo-600 font-semibold" title="Direct Line Manager / Level 1 Approver">👤 Mgr: {{ $user->employee->lineManager->name }}</span>
                                    @endif
                                </div>
                            </td>

                            <td class="py-3.5 px-4 whitespace-nowrap">
                                @if($user->telegram_id)
                                    <div class="flex items-center space-x-2">
                                        <span class="text-blue-600 font-mono text-[11px] flex items-center space-x-1">
                                            <span>📱</span>
                                            <span>{{ $user->telegram_username ? '@' . $user->telegram_username : 'ID: ' . $user->telegram_id }}</span>
                                        </span>
                                        <form method="POST" action="{{ route('portal.admin.users.unlink-telegram', $user->id) }}" data-confirm="Unlink Telegram account for {{ $user->name }}? The user will have to link again via Telegram." onsubmit="return confirm(this.dataset.confirm);" class="inline">
                                            @csrf
                                            <button type="submit" class="text-[10px] text-rose-500 hover:text-rose-700 underline font-semibold cursor-pointer" title="Unlink Telegram Account">Unlink</button>
                                        </form>
                                    </div>
                                @elseif($user->telegram_username)
                                    <span class="text-blue-600 font-mono text-[11px] flex items-center space-x-1">
                                        <span>📱</span>
                                        <span>@ {{ $user->telegram_username }}</span>
                                    </span>
                                @else
                                    <span class="text-slate-400 text-[11px]">Unlinked</span>
                                @endif
                            </td>

                            <td class="py-3.5 px-4 whitespace-nowrap">
                                <div class="flex flex-wrap gap-1">
                                    @if($user->isItStaff())
                                        @foreach($user->roles as $role)
                                            @if($role->name === 'system_admin')
                                                <span class="bg-red-100 text-red-800 font-extrabold text-[9px] uppercase px-1.5 py-0.2 rounded border border-red-200">Admin</span>
                                            @elseif($role->name === 'hod')
                                                <span class="bg-indigo-100 text-indigo-800 font-extrabold text-[9px] uppercase px-1.5 py-0.2 rounded border border-indigo-200">IT HOD</span>
                                            @elseif($role->name === 'helpdesk')
                                                <span class="bg-blue-100 text-blue-800 font-extrabold text-[9px] uppercase px-1.5 py-0.2 rounded border border-blue-200">Help Desk</span>
                                            @elseif($role->name === 'technician')
                                                <span class="bg-emerald-100 text-emerald-800 font-extrabold text-[9px] uppercase px-1.5 py-0.2 rounded border border-emerald-200">Technician</span>
                                            @endif
                                        @endforeach
                                    @else
                                        <span class="bg-slate-100 text-slate-700 font-medium text-[9px] uppercase px-1.5 py-0.2 rounded border border-slate-200">Requester</span>
                                        @foreach($user->getApproverBadges() as $badge)
                                            <span class="{{ $badge['class'] }} font-extrabold text-[9px] uppercase px-1.5 py-0.2 rounded border" title="{{ ($badge['branch'] ?? 'HQ') }} • {{ $badge['department'] ?? '' }}">
                                                {{ $badge['label'] }}
                                            </span>
                                        @endforeach
                                    @endif
                                </div>
                            </td>

                            <td class="py-3.5 px-6 text-right whitespace-nowrap space-x-2">
                                <button type="button"
                                        @click="openEditModal({{ json_encode($user) }}, {{ $user->isItStaff() ? 'true' : 'false' }}, {{ json_encode($user->getApproverBadges()) }})"
                                        class="text-[11px] text-blue-600 hover:text-blue-800 font-bold hover:underline inline-flex items-center space-x-1 cursor-pointer">
                                    <span>✏️</span>
                                    <span>Edit</span>
                                </button>

                                @if($user->isItStaff())
                                    <button type="button"
                                            @click="targetUser = {{ json_encode($user) }}; userRoles = {{ json_encode($user->roles->pluck('id')) }}; roleModal = true"
                                            class="text-[11px] text-indigo-600 hover:underline font-semibold cursor-pointer">
                                        Roles
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-8 text-center text-slate-400 text-xs">
                                @if(!empty($search))
                                    No staff or users found matching "<span class="font-bold text-slate-700">{{ $search }}</span>". 
                                    <a href="{{ route('portal.admin.users', array_filter(['filter' => $filter !== 'all' ? $filter : null, 'per_page' => (isset($perPage) && $perPage != 25) ? $perPage : null])) }}" class="text-indigo-600 hover:underline font-bold ml-1">Clear search</a>
                                @else
                                    No users found.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Pagination & Results Summary Footer -->
        <div class="px-6 py-4 border-t border-slate-100 bg-slate-50/60 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div class="text-xs text-slate-500 font-medium flex items-center space-x-1.5">
                <span>Showing</span>
                <span class="font-bold text-slate-700">{{ $users->firstItem() ?? 0 }}</span>
                <span>to</span>
                <span class="font-bold text-slate-700">{{ $users->lastItem() ?? 0 }}</span>
                <span>of</span>
                <span class="font-bold text-slate-700">{{ $users->total() }}</span>
                <span>users & staff</span>
            </div>

            <div class="flex items-center space-x-4">
                <div class="flex items-center space-x-1.5 text-xs text-slate-500">
                    <span class="text-[11px] text-slate-400 font-semibold">Per page:</span>
                    @foreach([10, 25, 50, 100] as $size)
                        <a href="{{ request()->fullUrlWithQuery(['per_page' => $size, 'page' => 1]) }}"
                           class="px-2 py-0.5 rounded-md text-[11px] font-bold transition {{ ($perPage ?? 25) == $size ? 'bg-indigo-600 text-white' : 'bg-slate-200/70 hover:bg-slate-200 text-slate-600' }}">
                            {{ $size }}
                        </a>
                    @endforeach
                </div>

                @if($users->hasPages())
                    <div class="shrink-0">
                        {{ $users->links() }}
                    </div>
                @endif
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- 1. CREATE IT STAFF USER MODAL              -->
    <!-- ========================================== -->
    <template x-teleport="body">
    <div x-show="createUserModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4" x-cloak>
        <div @click.away="createUserModal = false" class="bg-white rounded-3xl max-w-lg w-full shadow-2xl shadow-slate-950/40 ring-1 ring-slate-900/5 p-6 space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <div class="flex items-center space-x-2">
                    <span class="text-xl">🛠️</span>
                    <div>
                        <h3 class="text-base font-bold text-slate-900">Register / Promote IT Staff</h3>
                        <p class="text-[11px] text-slate-500">Assign operational roles to IT team members. AD users log in with their Windows domain password.</p>
                    </div>
                </div>
                <button type="button" @click="createUserModal = false" class="text-slate-400 hover:text-slate-600 text-sm font-bold">✕</button>
            </div>
            
            <form method="POST" action="{{ route('portal.admin.users.store') }}" class="space-y-4">
                @csrf

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Full Name</label>
                        <input type="text" name="name" required placeholder="e.g. Sem Boran" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Corporate Email / AD Login</label>
                        <input type="email" name="email" required placeholder="e.g. boran.sem@cbvh.com.kh" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Local Password (Optional)</label>
                        <input type="text" name="password" placeholder="Default: Password123!" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                        <p class="text-[10px] text-slate-400 mt-0.5">Optional for AD users. Default: Password123!</p>
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Telegram Username (Optional)</label>
                        <input type="text" name="telegram_username" placeholder="e.g. boran_sem" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    </div>
                </div>

                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1.5">Assign Operational IT Roles</label>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        @foreach($roles as $role)
                            <label class="flex items-center space-x-2.5 p-2.5 rounded-xl border border-slate-200 hover:bg-slate-50 cursor-pointer transition">
                                <input type="checkbox" name="roles[]" value="{{ $role->id }}" {{ $role->name === 'technician' ? 'checked' : '' }} class="rounded text-indigo-600 focus:ring-indigo-500">
                                <div>
                                    <div class="text-xs font-bold text-slate-800">{{ $role->label }}</div>
                                    <div class="text-[9px] text-slate-400 font-mono">{{ $role->name }}</div>
                                </div>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="flex justify-end space-x-2 pt-3 border-t border-slate-100">
                    <button type="button" @click="createUserModal = false" class="px-4 py-2 text-xs text-slate-600 font-semibold hover:bg-slate-100 rounded-xl transition">Cancel</button>
                    <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs rounded-xl shadow-xs transition">Save IT Staff User</button>
                </div>
            </form>
        </div>
    </div>
    </template>

    <!-- ========================================== -->
    <!-- 2. CREATE TMA EMPLOYEE MODAL               -->
    <!-- ========================================== -->
    <template x-teleport="body">
    <div x-show="createTmaModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 sm:p-6" x-cloak>
        <div @click.away="createTmaModal = false" class="bg-white rounded-3xl max-w-4xl w-full shadow-2xl shadow-slate-950/40 ring-1 ring-slate-900/5 border border-slate-100 flex flex-col max-h-[92vh] overflow-hidden">
            <!-- Fixed Header -->
            <div class="px-5 py-4 sm:px-6 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between shrink-0">
                <div class="flex items-center space-x-3.5">
                    <div class="w-10 h-10 rounded-2xl bg-blue-600 text-white font-bold text-base flex items-center justify-center shadow-xs shrink-0">
                        📱
                    </div>
                    <div>
                        <div class="flex items-center space-x-2">
                            <h3 class="text-base sm:text-lg font-bold text-slate-900">Register TMA Employee / Requester</h3>
                            <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-700 border border-blue-200">
                                Requester Role
                            </span>
                        </div>
                        <p class="text-xs text-slate-500 mt-0.5">Pre-register company employee for Telegram Mini App &amp; department approval routing.</p>
                    </div>
                </div>
                <button type="button" @click="createTmaModal = false" class="text-slate-400 hover:text-slate-700 p-2 rounded-xl hover:bg-slate-200/60 transition cursor-pointer">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>

            <form method="POST" action="{{ route('portal.admin.users.tma.store') }}" class="flex flex-col flex-1 overflow-hidden">
                @csrf

                <!-- Scrollable Body -->
                <div class="p-5 sm:p-6 space-y-4 overflow-y-auto flex-1">
                    <!-- 2-Column Balanced Grid -->
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">

                        <!-- Left Panel: Identity & Access -->
                        <div class="p-4 sm:p-5 bg-slate-50/70 rounded-2xl border border-slate-200/80 flex flex-col justify-between space-y-3.5">
                            <div>
                                <div class="flex items-center justify-between border-b border-slate-200/70 pb-2.5 mb-3.5">
                                    <span class="text-xs font-extrabold text-slate-700 uppercase tracking-wider flex items-center space-x-1.5">
                                        <span>👤</span>
                                        <span>Identity &amp; Contact</span>
                                    </span>
                                    <span class="text-[10px] text-slate-400 font-medium">Credentials &amp; Login</span>
                                </div>

                                <!-- Name & Email -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Full Name <span class="text-rose-500">*</span></label>
                                        <input type="text" name="name" required placeholder="e.g. Sokha Chan" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Corporate Email <span class="text-rose-500">*</span></label>
                                        <input type="email" name="email" required placeholder="e.g. sokha.chan@cbvh.com.kh" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                                    </div>
                                </div>

                                <!-- Employee Code & Phone -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Employee ID Code <span class="text-rose-500">*</span></label>
                                        <input type="text" name="employee_code" required placeholder="e.g. EMP-1009" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono font-bold uppercase">
                                        <p class="text-[10px] text-slate-400 mt-0.5">Used for TMA account link matching.</p>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Phone Number (Optional)</label>
                                        <input type="text" name="phone" placeholder="e.g. +855 12 333 444" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                                    </div>
                                </div>

                                <!-- Telegram Username & Web Login Password -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Telegram Handle</label>
                                        <input type="text" name="telegram_username" placeholder="e.g. chan_sokha" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                                        <p class="text-[10px] text-slate-400 mt-0.5">Optional. Pre-binds Telegram account.</p>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Web Login Password</label>
                                        <input type="text" name="password" placeholder="Default: Password123!" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                                        <p class="text-[10px] text-slate-400 mt-0.5">Used for TMA web login fallback.</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Right Panel: Organization Placement -->
                        <div class="p-4 sm:p-5 bg-slate-50/70 rounded-2xl border border-slate-200/80 flex flex-col justify-between space-y-3.5">
                            <div>
                                <div class="flex items-center justify-between border-b border-slate-200/70 pb-2.5 mb-3.5">
                                    <span class="text-xs font-extrabold text-slate-700 uppercase tracking-wider flex items-center space-x-1.5">
                                        <span>🏢</span>
                                        <span>Organization Placement</span>
                                    </span>
                                    <a href="{{ route('portal.admin.organization') }}" target="_blank" class="text-[10px] text-indigo-600 hover:text-indigo-800 font-bold hover:underline flex items-center space-x-0.5">
                                        <span>⚙️ Manage Depts &amp; Branches</span>
                                        <span>↗</span>
                                    </a>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3.5">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Department</label>
                                        <select name="department_id" x-model="createDeptId" required class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                                            @foreach($departments as $dept)
                                                <option value="{{ $dept->id }}">{{ $dept->name }} ({{ $dept->code }})</option>
                                            @endforeach
                                        </select>
                                        <p class="text-[10px] text-slate-400 mt-0.5">Directs HOD service request approvals.</p>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Branch / Location</label>
                                        <select name="branch_id" x-model="createBranchId" required class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                                            @foreach($branches as $branch)
                                                <option value="{{ $branch->id }}">{{ $branch->name }} ({{ $branch->code }})</option>
                                            @endforeach
                                        </select>
                                        <p class="text-[10px] text-slate-400 mt-0.5">Physical office for equipment support.</p>
                                    </div>
                                </div>

                                <!-- Direct Line Manager / Team Leader (Option B) -->
                                <div class="space-y-1.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase">Direct Line Manager / Team Leader</label>

                                        <!-- Smart Scope Toggle -->
                                        <div class="flex items-center space-x-1 text-[10px] font-bold shrink-0">
                                            <span class="text-slate-400">Show:</span>
                                            <button type="button"
                                                    @click="createManagerScope = 'same'"
                                                    :class="createManagerScope === 'same' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                                                    class="px-2 py-0.5 rounded-lg transition cursor-pointer">
                                                🎯 Same (<span x-text="getSameCount(createDeptId, createBranchId)"></span>)
                                            </button>
                                            <button type="button"
                                                    @click="createManagerScope = 'all'"
                                                    :class="createManagerScope === 'all' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                                                    class="px-2 py-0.5 rounded-lg transition cursor-pointer">
                                                🌐 All (<span x-text="candidates.length"></span>)
                                            </button>
                                        </div>
                                    </div>

                                    <!-- Hidden input bound to form submission -->
                                    <input type="hidden" name="line_manager_user_id" :value="createManagerId">

                                    <!-- Selected State Card -->
                                    <template x-if="createManagerId && getSelectedManager(createManagerId)">
                                        <div class="p-2.5 bg-blue-50/70 border border-blue-200 rounded-2xl flex items-center justify-between">
                                            <div class="flex items-center space-x-2.5 truncate">
                                                <div class="w-8 h-8 rounded-full bg-blue-600 text-white font-bold text-xs flex items-center justify-center shrink-0"
                                                     x-text="getSelectedManager(createManagerId)?.initials"></div>
                                                <div class="truncate">
                                                    <div class="flex items-center space-x-1.5">
                                                        <span class="text-xs font-bold text-slate-900 truncate" x-text="getSelectedManager(createManagerId)?.name"></span>
                                                        <span class="text-[9px] font-mono px-1.5 py-0.2 rounded bg-blue-100 text-blue-700 font-bold"
                                                              x-text="getSelectedManager(createManagerId)?.dept_code || 'STAFF'"></span>
                                                        <span class="text-[9px] px-1.5 py-0.2 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold"
                                                              x-text="getSelectedManager(createManagerId)?.branch_code || 'HQ'"></span>
                                                    </div>
                                                    <div class="text-[10px] text-slate-500 truncate" x-text="getSelectedManager(createManagerId)?.email"></div>
                                                </div>
                                            </div>
                                            <div class="flex items-center space-x-1 shrink-0">
                                                <button type="button"
                                                        @click="createManagerDropdownOpen = !createManagerDropdownOpen"
                                                        class="text-xs text-blue-600 hover:text-blue-800 font-bold px-2 py-1 rounded-lg hover:bg-blue-100 transition cursor-pointer">
                                                    Change
                                                </button>
                                                <button type="button"
                                                        @click="createManagerId = ''; createManagerSearch = ''"
                                                        class="text-xs text-rose-500 hover:text-rose-700 font-bold px-2 py-1 rounded-lg hover:bg-rose-50 transition cursor-pointer" title="Reset to Auto Fallback">
                                                    ✕ Clear
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    <!-- Unselected / Auto Fallback State -->
                                    <template x-if="!createManagerId">
                                        <div class="relative">
                                            <div @click="createManagerDropdownOpen = true"
                                                 class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white hover:border-blue-400 cursor-pointer flex items-center justify-between shadow-2xs">
                                                <div class="flex items-center space-x-2 text-slate-500 font-medium truncate">
                                                    <span class="text-amber-500 font-bold">⚡</span>
                                                    <span class="truncate">Auto (Department Approver Card Fallback)</span>
                                                </div>
                                                <span class="text-xs text-slate-400 shrink-0">🔍 Select ▾</span>
                                            </div>
                                        </div>
                                    </template>

                                    <!-- Searchable Dropdown Combobox -->
                                    <div x-show="createManagerDropdownOpen"
                                         @click.away="createManagerDropdownOpen = false"
                                         class="relative z-50 mt-1.5 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden"
                                         x-cloak>

                                        <!-- Live Search Box inside Combobox -->
                                        <div class="p-2 border-b border-slate-100 bg-slate-50/50 flex items-center space-x-2">
                                            <div class="relative w-full">
                                                <span class="absolute left-2.5 top-2 text-slate-400 text-xs">🔍</span>
                                                <input type="text"
                                                       x-model="createManagerSearch"
                                                       placeholder="Type name, email, or code to filter..."
                                                       class="w-full text-xs pl-7 pr-7 py-1.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                                                <button type="button" x-show="createManagerSearch" @click="createManagerSearch = ''" class="absolute right-2 top-1.5 text-xs text-slate-400 hover:text-slate-600">✕</button>
                                            </div>
                                        </div>

                                        <!-- Options List -->
                                        <div class="max-h-48 overflow-y-auto divide-y divide-slate-100 p-1">
                                            <!-- Option 0: Auto Fallback Option -->
                                            <div @click="createManagerId = ''; createManagerDropdownOpen = false; createManagerSearch = ''"
                                                 class="p-2 hover:bg-amber-50/80 rounded-xl cursor-pointer flex items-center justify-between transition"
                                                 :class="!createManagerId ? 'bg-amber-50/60 font-bold' : ''">
                                                <div class="flex items-center space-x-2 truncate">
                                                    <span class="text-amber-500">⚡</span>
                                                    <div>
                                                        <div class="text-xs font-bold text-slate-800">-- Auto (Department Approver Card Fallback) --</div>
                                                        <div class="text-[10px] text-slate-400">Routes to department's configured Team Leader / HOD</div>
                                                    </div>
                                                </div>
                                                <template x-if="!createManagerId">
                                                    <span class="text-amber-600 font-bold text-xs">✓ Active</span>
                                                </template>
                                            </div>

                                            <!-- List of Filtered Candidates -->
                                            <template x-for="candidate in getFilteredManagers(createManagerSearch, createDeptId, createBranchId, createManagerScope)" :key="candidate.id">
                                                <div @click="createManagerId = candidate.id; createManagerDropdownOpen = false; createManagerSearch = ''"
                                                     class="p-2 hover:bg-blue-50/80 rounded-xl cursor-pointer flex items-center justify-between transition"
                                                     :class="createManagerId == candidate.id ? 'bg-blue-50 font-bold' : ''">
                                                    <div class="flex items-center space-x-2.5 truncate">
                                                        <div class="w-7 h-7 rounded-full bg-slate-800 text-white font-bold text-[10px] flex items-center justify-center shrink-0"
                                                             x-text="candidate.initials"></div>
                                                        <div class="truncate">
                                                            <div class="flex items-center space-x-1.5">
                                                                <span class="text-xs font-bold text-slate-900 truncate" x-text="candidate.name"></span>
                                                                <span class="text-[9px] font-mono px-1 py-0.2 rounded bg-blue-50 text-blue-700 border border-blue-200"
                                                                      x-text="candidate.dept_code || 'STAFF'"></span>
                                                                <span class="text-[9px] px-1 py-0.2 rounded bg-emerald-50 text-emerald-700 border border-emerald-200"
                                                                      x-text="candidate.branch_code || 'HQ'"></span>
                                                            </div>
                                                            <div class="text-[10px] text-slate-400 truncate" x-text="candidate.employee_code ? (candidate.employee_code + (candidate.roles ? ' • ' + candidate.roles : '')) : (candidate.roles || '')"></div>
                                                        </div>
                                                    </div>
                                                    <template x-if="createManagerId == candidate.id">
                                                        <span class="text-blue-600 font-bold text-xs shrink-0">✓ Selected</span>
                                                    </template>
                                                </div>
                                            </template>

                                            <!-- Empty State inside Combobox -->
                                            <div x-show="getFilteredManagers(createManagerSearch, createDeptId, createBranchId, createManagerScope).length === 0"
                                                 class="py-4 text-center text-xs text-slate-400 space-y-1">
                                                <div>No candidates found in this scope.</div>
                                                <button type="button" @click="createManagerScope = 'all'; createManagerSearch = ''" class="text-blue-600 font-bold hover:underline text-[11px]">
                                                    🌐 Switch to All Company candidates
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <p class="text-[10px] text-slate-400">Option B: Service requests from this employee route directly to this Team Leader for Level 1 review.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Compact Info Strip -->
                    <div class="px-4 py-2.5 bg-blue-50/70 rounded-2xl border border-blue-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-[11px] text-blue-800">
                        <div class="flex items-center space-x-2">
                            <span class="text-sm shrink-0">ℹ️</span>
                            <span><strong>Standard TMA Account:</strong> Created with the <strong>Requester</strong> role for Telegram service requests.</span>
                        </div>
                        <a href="{{ url('portal/admin/approvers') }}" class="underline font-bold text-blue-700 hover:text-blue-950 shrink-0">
                            Configure in Approvers &amp; Levels ↗
                        </a>
                    </div>
                </div>

                <!-- Fixed Footer -->
                <div class="px-5 py-3.5 sm:px-6 border-t border-slate-100 bg-slate-50/60 flex items-center justify-between shrink-0">
                    <span class="text-[11px] text-slate-400 hidden sm:inline">Default password is <code class="font-mono text-slate-600">Password123!</code> if left blank.</span>
                    <div class="flex items-center space-x-2.5 ml-auto">
                        <button type="button" @click="createTmaModal = false" class="px-4 py-2 text-xs text-slate-600 font-semibold hover:bg-slate-200/70 rounded-xl transition cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs rounded-xl shadow-xs transition cursor-pointer">Save TMA Employee</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    </template>

    <!-- ========================================== -->
    <!-- 3. EDIT ROLES MODAL                        -->
    <!-- ========================================== -->
    <template x-teleport="body">
    <div x-show="roleModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4" x-cloak>
        <div @click.away="roleModal = false" class="bg-white rounded-3xl max-w-md w-full shadow-2xl shadow-slate-950/40 ring-1 ring-slate-900/5 p-6 space-y-4">
            <h3 class="text-base font-bold text-slate-800">
                Assign Roles: <span class="text-indigo-600" x-text="targetUser.name"></span>
            </h3>
            <p class="text-xs text-slate-500">Assign IT Portal operational roles (e.g. Technician, Help Desk, IT HOD, System Administrator).</p>
            
            <form :action="'{{ url('portal/admin/users') }}/' + targetUser.id + '/roles'" method="POST" class="space-y-4">
                @csrf
                <div class="space-y-2">
                    @foreach($allRoles->whereIn('name', ['technician', 'helpdesk', 'system_admin', 'hod']) as $role)
                        <label class="flex items-center space-x-3 p-3 rounded-2xl border border-slate-200 hover:bg-slate-50 cursor-pointer transition">
                            <input type="checkbox" name="roles[]" value="{{ $role->id }}" :checked="userRoles.includes({{ $role->id }})" class="rounded text-indigo-600 focus:ring-indigo-500">
                            <div>
                                <div class="text-xs font-bold text-slate-800">{{ $role->label }}</div>
                                <div class="text-[10px] text-slate-400 font-mono">{{ $role->name }}</div>
                            </div>
                        </label>
                    @endforeach
                </div>

                <div class="flex justify-end space-x-2 pt-2">
                    <button type="button" @click="roleModal = false" class="px-3.5 py-2 text-xs text-slate-600 font-semibold">Cancel</button>
                    <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs rounded-xl shadow-xs transition">Update Roles</button>
                </div>
            </form>
        </div>
    </div>
    </template>

    <!-- ========================================== -->
    <!-- 4. EDIT USER & EMPLOYEE MODAL              -->
    <!-- ========================================== -->
    <template x-teleport="body">
    <div x-show="editUserModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 sm:p-6" x-cloak>
        <div @click.away="editUserModal = false" class="bg-white rounded-3xl max-w-4xl w-full shadow-2xl shadow-slate-950/40 ring-1 ring-slate-900/5 border border-slate-100 flex flex-col max-h-[92vh] overflow-hidden">
            <!-- Modal Header (Fixed) -->
            <div class="p-5 sm:p-6 border-b border-slate-100 bg-slate-50/60 flex items-center justify-between shrink-0">
                <div class="flex items-center space-x-3.5">
                    <div class="w-10 h-10 rounded-2xl bg-indigo-600 text-white font-bold text-base flex items-center justify-center shadow-xs shrink-0">
                        ✏️
                    </div>
                    <div>
                        <div class="flex items-center space-x-2">
                            <h3 class="text-base sm:text-lg font-bold text-slate-900">
                                Edit User Profile: <span class="text-indigo-600" x-text="editForm.name"></span>
                            </h3>
                            <span x-show="isTargetStaff" class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 border border-indigo-200">
                                🛠️ IT Staff
                            </span>
                            <span x-show="!isTargetStaff" class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-700 border border-blue-200">
                                📱 TMA Employee
                            </span>
                        </div>
                        <p class="text-xs text-slate-500 mt-0.5">Manage personal credentials, department & branch placement, line manager approval hierarchy, and assigned roles.</p>
                    </div>
                </div>
                <button type="button" @click="editUserModal = false" class="text-slate-400 hover:text-slate-700 p-2 rounded-xl hover:bg-slate-200/60 transition cursor-pointer">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>

            <!-- Modal Form (Scrollable) -->
            <form :action="'{{ url('portal/admin/users') }}/' + editForm.id" method="POST" class="flex flex-col flex-1 overflow-hidden">
                @csrf
                @method('PUT')
                <input type="hidden" name="is_it_staff" :value="isTargetStaff ? '1' : '0'">

                <div class="p-5 sm:p-6 space-y-6 overflow-y-auto flex-1">
                    <!-- Top 2-Column Balanced Grid -->
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
                        
                        <!-- Left Panel: Identity & Contact -->
                        <div class="p-4 sm:p-5 bg-slate-50/70 rounded-2xl border border-slate-200/80 flex flex-col justify-between space-y-4">
                            <div>
                                <div class="flex items-center justify-between border-b border-slate-200/70 pb-2.5 mb-4">
                                    <span class="text-xs font-extrabold text-slate-700 uppercase tracking-wider flex items-center space-x-1.5">
                                        <span>👤</span>
                                        <span>Identity & Contact</span>
                                    </span>
                                    <span class="text-[10px] text-slate-400 font-medium">Basic Credentials</span>
                                </div>

                                <!-- Name & Email -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Full Name <span class="text-rose-500">*</span></label>
                                        <input type="text" name="name" x-model="editForm.name" required class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Corporate Email <span class="text-rose-500">*</span></label>
                                        <input type="email" name="email" x-model="editForm.email" required class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                    </div>
                                </div>

                                <!-- Employee Code & Phone -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3">
                                    <div x-show="!isTargetStaff">
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Employee ID Code</label>
                                        <input type="text" name="employee_code" x-model="editForm.employee_code" placeholder="e.g. EMP-1008" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 uppercase font-mono font-bold">
                                    </div>
                                    <div :class="isTargetStaff ? 'sm:col-span-2' : ''">
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Phone Number (Optional)</label>
                                        <input type="text" name="phone" x-model="editForm.phone" placeholder="e.g. +855 12 345 678" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                    </div>
                                </div>

                                <!-- Telegram Username & Password -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Telegram Handle</label>
                                        <div class="relative flex items-center">
                                            <span class="absolute left-3.5 text-xs text-slate-400 font-bold select-none pointer-events-none">@</span>
                                            <input type="text" name="telegram_username" x-model="editForm.telegram_username" placeholder="username" class="w-full text-xs pl-8 pr-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                        </div>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Reset Password</label>
                                        <input type="text" name="password" placeholder="Leave blank to keep current" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                    </div>
                                </div>
                            </div>

                            <!-- Telegram Binding Box -->
                            <div x-show="editForm.telegram_id" class="p-3 bg-blue-50/90 rounded-xl border border-blue-200 flex items-center justify-between gap-2 mt-2">
                                <div class="flex items-center space-x-2">
                                    <span class="text-lg">📱</span>
                                    <div>
                                        <div class="text-[11px] font-bold text-blue-900">Telegram Account Linked</div>
                                        <div class="text-[10px] text-blue-700">Chat ID: <span class="font-mono font-bold" x-text="editForm.telegram_id"></span></div>
                                    </div>
                                </div>
                                <label class="inline-flex items-center space-x-1.5 text-xs font-bold text-rose-600 hover:text-rose-800 cursor-pointer shrink-0">
                                    <input type="checkbox" name="unlink_telegram" value="1" class="rounded text-rose-600 focus:ring-rose-500">
                                    <span>Unlink Account</span>
                                </label>
                            </div>
                        </div>

                        <!-- Right Panel: Organization & Reporting Line -->
                        <div class="p-4 sm:p-5 bg-slate-50/70 rounded-2xl border border-slate-200/80 flex flex-col justify-between space-y-4">
                            <div>
                                <div class="flex items-center justify-between border-b border-slate-200/70 pb-2.5 mb-4">
                                    <span class="text-xs font-extrabold text-slate-700 uppercase tracking-wider flex items-center space-x-1.5">
                                        <span>🏢</span>
                                        <span>Organization Placement</span>
                                    </span>
                                    <span class="text-[10px] text-slate-400 font-medium">Department & Approver</span>
                                </div>

                                <!-- Department & Branch -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Department</label>
                                        <select name="department_id" x-model="editForm.department_id" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                            <option value="">-- No Department Assigned --</option>
                                            @foreach($departments as $dept)
                                                <option value="{{ $dept->id }}">{{ $dept->name }} ({{ $dept->code }})</option>
                                            @endforeach
                                        </select>
                                        <p class="text-[10px] text-slate-400 mt-1">HOD approvals route to this department.</p>
                                    </div>
                                    <div>
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Branch / Location</label>
                                        <select name="branch_id" x-model="editForm.branch_id" class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                            <option value="">-- No Branch Assigned --</option>
                                            @foreach($branches as $branch)
                                                <option value="{{ $branch->id }}">{{ $branch->name }} ({{ $branch->code }})</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>

                                <!-- Direct Line Manager / Team Leader -->
                                <div class="space-y-1.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="block text-[11px] font-bold text-slate-600 uppercase truncate">Direct Line Manager / Approver</label>
                                        
                                        <!-- Scope Toggle -->
                                        <div class="flex items-center space-x-1 text-[10px] font-bold shrink-0">
                                            <span class="text-slate-400 hidden sm:inline">Scope:</span>
                                            <button type="button" 
                                                    @click="editManagerScope = 'same'"
                                                    :class="editManagerScope === 'same' ? 'bg-indigo-600 text-white' : 'bg-slate-200/70 text-slate-600 hover:bg-slate-200'"
                                                    class="px-2 py-0.5 rounded-lg transition cursor-pointer">
                                                🎯 Same (<span x-text="getSameCount(editForm.department_id, editForm.branch_id, editForm.id)"></span>)
                                            </button>
                                            <button type="button" 
                                                    @click="editManagerScope = 'all'"
                                                    :class="editManagerScope === 'all' ? 'bg-indigo-600 text-white' : 'bg-slate-200/70 text-slate-600 hover:bg-slate-200'"
                                                    class="px-2 py-0.5 rounded-lg transition cursor-pointer">
                                                🌐 All (<span x-text="candidates.filter(c => c.id != editForm.id).length"></span>)
                                            </button>
                                        </div>
                                    </div>

                                    <input type="hidden" name="line_manager_user_id" :value="editForm.line_manager_user_id">

                                    <!-- Selected State Card -->
                                    <template x-if="editForm.line_manager_user_id && getSelectedManager(editForm.line_manager_user_id)">
                                        <div class="p-3 bg-indigo-50/70 border border-indigo-200 rounded-2xl flex items-center justify-between">
                                            <div class="flex items-center space-x-3 truncate">
                                                <div class="w-8 h-8 rounded-full bg-indigo-600 text-white font-bold text-xs flex items-center justify-center shrink-0 shadow-2xs" 
                                                     x-text="getSelectedManager(editForm.line_manager_user_id)?.initials"></div>
                                                <div class="truncate">
                                                    <div class="flex items-center space-x-1.5">
                                                        <span class="text-xs font-bold text-slate-900 truncate" x-text="getSelectedManager(editForm.line_manager_user_id)?.name"></span>
                                                        <span class="text-[9px] font-mono px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700 font-bold" 
                                                              x-text="getSelectedManager(editForm.line_manager_user_id)?.dept_code || 'STAFF'"></span>
                                                        <span class="text-[9px] px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold" 
                                                              x-text="getSelectedManager(editForm.line_manager_user_id)?.branch_code || 'HQ'"></span>
                                                    </div>
                                                    <div class="text-[10px] text-slate-500 truncate" x-text="getSelectedManager(editForm.line_manager_user_id)?.email"></div>
                                                </div>
                                            </div>
                                            <div class="flex items-center space-x-1 shrink-0">
                                                <button type="button" 
                                                        @click="editManagerDropdownOpen = !editManagerDropdownOpen"
                                                        class="text-xs text-indigo-600 hover:text-indigo-800 font-bold px-2 py-1 rounded-lg hover:bg-indigo-100 transition cursor-pointer">
                                                    Change
                                                </button>
                                                <button type="button" 
                                                        @click="editForm.line_manager_user_id = ''; editManagerSearch = ''"
                                                        class="text-xs text-rose-500 hover:text-rose-700 font-bold px-2 py-1 rounded-lg hover:bg-rose-50 transition cursor-pointer" title="Reset to Auto Fallback">
                                                    ✕ Clear
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    <!-- Unselected / Auto Fallback State -->
                                    <template x-if="!editForm.line_manager_user_id">
                                        <div class="relative">
                                            <div @click="editManagerDropdownOpen = true" 
                                                 class="w-full text-xs px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white hover:border-indigo-400 cursor-pointer flex items-center justify-between shadow-2xs">
                                                <div class="flex items-center space-x-2 text-slate-600 font-medium truncate">
                                                    <span class="text-amber-500 font-bold">⚡</span>
                                                    <span class="truncate">Auto (Department Head / Team Lead)</span>
                                                </div>
                                                <span class="text-xs text-indigo-600 font-semibold shrink-0 ml-2">🔍 Select Manager ▾</span>
                                            </div>
                                        </div>
                                    </template>

                                    <!-- Searchable Dropdown Combobox -->
                                    <div x-show="editManagerDropdownOpen" 
                                         @click.away="editManagerDropdownOpen = false" 
                                         class="relative z-50 mt-1.5 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden" 
                                         x-cloak>
                                        
                                        <div class="p-2 border-b border-slate-100 bg-slate-50/50 flex items-center space-x-2">
                                            <div class="relative w-full">
                                                <span class="absolute left-2.5 top-2 text-slate-400 text-xs">🔍</span>
                                                <input type="text"
                                                       x-model="editManagerSearch"
                                                       placeholder="Type name, email, or code to filter..."
                                                       class="w-full text-xs pl-7 pr-7 py-1.5 rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                                <button type="button" x-show="editManagerSearch" @click="editManagerSearch = ''" class="absolute right-2 top-1.5 text-xs text-slate-400 hover:text-slate-600">✕</button>
                                            </div>
                                        </div>

                                        <div class="max-h-52 overflow-y-auto divide-y divide-slate-100 p-1">
                                            <div @click="editForm.line_manager_user_id = ''; editManagerDropdownOpen = false; editManagerSearch = ''"
                                                 class="p-2 hover:bg-amber-50/80 rounded-xl cursor-pointer flex items-center justify-between transition"
                                                 :class="!editForm.line_manager_user_id ? 'bg-amber-50/60 font-bold' : ''">
                                                <div class="flex items-center space-x-2 truncate">
                                                    <span class="text-amber-500">⚡</span>
                                                    <div>
                                                        <div class="text-xs font-bold text-slate-800">-- Auto (Department Head / Team Lead Fallback) --</div>
                                                        <div class="text-[10px] text-slate-400">Routes to department's configured Team Leader / HOD</div>
                                                    </div>
                                                </div>
                                                <template x-if="!editForm.line_manager_user_id">
                                                    <span class="text-amber-600 font-bold text-xs">✓ Active</span>
                                                </template>
                                            </div>

                                            <template x-for="candidate in getFilteredManagers(editManagerSearch, editForm.department_id, editForm.branch_id, editManagerScope, editForm.id)" :key="candidate.id">
                                                <div @click="editForm.line_manager_user_id = candidate.id; editManagerDropdownOpen = false; editManagerSearch = ''"
                                                     class="p-2 hover:bg-indigo-50/80 rounded-xl cursor-pointer flex items-center justify-between transition"
                                                     :class="editForm.line_manager_user_id == candidate.id ? 'bg-indigo-50 font-bold' : ''">
                                                    <div class="flex items-center space-x-2.5 truncate">
                                                        <div class="w-7 h-7 rounded-full bg-slate-800 text-white font-bold text-[10px] flex items-center justify-center shrink-0" 
                                                             x-text="candidate.initials"></div>
                                                        <div class="truncate">
                                                            <div class="flex items-center space-x-1.5">
                                                                <span class="text-xs font-bold text-slate-900 truncate" x-text="candidate.name"></span>
                                                                <span class="text-[9px] font-mono px-1 py-0.2 rounded bg-indigo-50 text-indigo-700 border border-indigo-200" 
                                                                      x-text="candidate.dept_code || 'STAFF'"></span>
                                                                <span class="text-[9px] px-1 py-0.2 rounded bg-emerald-50 text-emerald-700 border border-emerald-200" 
                                                                      x-text="candidate.branch_code || 'HQ'"></span>
                                                            </div>
                                                            <div class="text-[10px] text-slate-400 truncate" x-text="candidate.employee_code ? (candidate.employee_code + (candidate.roles ? ' • ' + candidate.roles : '')) : (candidate.roles || '')"></div>
                                                        </div>
                                                    </div>
                                                    <template x-if="editForm.line_manager_user_id == candidate.id">
                                                        <span class="text-indigo-600 font-bold text-xs shrink-0">✓ Selected</span>
                                                    </template>
                                                </div>
                                            </template>

                                            <div x-show="getFilteredManagers(editManagerSearch, editForm.department_id, editForm.branch_id, editManagerScope, editForm.id).length === 0" 
                                                 class="py-4 text-center text-xs text-slate-400 space-y-1">
                                                <div>No candidates found in this scope.</div>
                                                <button type="button" @click="editManagerScope = 'all'; editManagerSearch = ''" class="text-indigo-600 font-bold hover:underline text-[11px]">
                                                    🌐 Switch to All Company candidates
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <p class="text-[10px] text-slate-400">Option B: Service requests from this employee route to this Team Leader for Level 1 review.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bottom Full-Width Panel: Roles & Approver Authority -->
                    <!-- SECTION A: IT Staff Configuration -->
                    <div x-show="isTargetStaff" class="p-5 bg-indigo-50/40 rounded-2xl border border-indigo-100 space-y-3">
                        <div class="flex items-center justify-between border-b border-indigo-100/80 pb-2.5">
                            <div>
                                <div class="text-xs font-bold text-slate-900 flex items-center space-x-1.5">
                                    <span>🛠️</span>
                                    <span>Assigned Operational IT Roles</span>
                                </div>
                                <p class="text-[11px] text-slate-500 mt-0.5">Select all technical operational roles for this IT staff account. Multiple roles may be combined:</p>
                            </div>
                            <span class="inline-flex items-center space-x-1 text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 border border-indigo-200">
                                <span>🌐</span>
                                <span>Web Portal Staff</span>
                            </span>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-1">
                            @foreach($allRoles->whereIn('name', ['technician', 'helpdesk', 'system_admin', 'hod']) as $role)
                                <label class="flex items-start space-x-3 p-3 bg-white rounded-xl border border-slate-200 hover:border-indigo-400 cursor-pointer transition shadow-2xs group">
                                    <input type="checkbox" name="roles[]" value="{{ $role->id }}"
                                           :checked="editForm.roles.includes({{ $role->id }})"
                                           :disabled="!isTargetStaff"
                                           @change="if ($event.target.checked) { if (!editForm.roles.includes({{ $role->id }})) editForm.roles.push({{ $role->id }}); } else { editForm.roles = editForm.roles.filter(id => id !== {{ $role->id }}); }"
                                           class="rounded text-indigo-600 focus:ring-indigo-500 mt-0.5 shrink-0">
                                    <div>
                                        <div class="text-xs font-bold text-slate-900 group-hover:text-indigo-600 transition">{{ $role->label }}</div>
                                        <div class="text-[10px] text-slate-400 font-mono">{{ $role->name }}</div>
                                        <div class="text-[10px] text-slate-500 mt-1 leading-snug">
                                            @if($role->name === 'technician')
                                                Hardware, field maintenance & ticket execution.
                                            @elseif($role->name === 'helpdesk')
                                                Ticket triage, employee chat & assignments.
                                            @elseif($role->name === 'hod')
                                                Approval escalation, hold approval & cockpit.
                                            @elseif($role->name === 'system_admin')
                                                Full administrative privileges & user control.
                                            @endif
                                        </div>
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <!-- SECTION B: TMA Employee Configuration -->
                    <div x-show="!isTargetStaff" class="p-5 bg-blue-50/40 rounded-2xl border border-blue-100 space-y-3">
                        <div class="flex items-center justify-between border-b border-blue-100/80 pb-2.5">
                            <div>
                                <div class="text-xs font-bold text-slate-900 flex items-center space-x-1.5">
                                    <span>📱</span>
                                    <span>Telegram Mini App (TMA) Employee & Approver Authority</span>
                                </div>
                                <p class="text-[11px] text-slate-500 mt-0.5">Company employee submitting requests and reviewing approvals via Telegram Mini App.</p>
                            </div>
                            <span class="inline-flex items-center space-x-1 text-[10px] font-semibold px-2.5 py-0.5 rounded-full bg-slate-200/80 text-slate-700">
                                <span>Requester</span>
                            </span>
                        </div>

                        <div>
                            <div class="flex items-center justify-between mb-2">
                                <label class="block text-[11px] font-bold text-slate-700 uppercase">Assigned Approver Status</label>
                                <a href="{{ url('portal/admin/approvers') }}" class="text-[10px] text-indigo-600 hover:text-indigo-800 font-bold hover:underline flex items-center space-x-1">
                                    <span>⚙️ Configure in Approvers & Levels</span>
                                    <span>↗</span>
                                </a>
                            </div>

                            <template x-if="editApproverBadges && editApproverBadges.length > 0">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                    <template x-for="(badge, idx) in editApproverBadges" :key="idx">
                                        <div class="p-3 bg-white rounded-xl border border-indigo-100 flex items-center justify-between shadow-2xs">
                                            <div class="flex items-center space-x-2">
                                                <span class="px-2 py-0.5 rounded text-[10px] font-extrabold uppercase border" :class="badge.class" x-text="badge.label"></span>
                                                <span class="text-xs text-slate-600 font-medium" x-show="badge.department" x-text="'(' + (badge.branch || 'HQ') + ' • ' + badge.department + ')'"></span>
                                            </div>
                                            <span class="text-[10px] text-emerald-600 font-bold flex items-center space-x-1">
                                                <span>●</span>
                                                <span>Active</span>
                                            </span>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <template x-if="!editApproverBadges || editApproverBadges.length === 0">
                                <div class="p-3 bg-white rounded-xl border border-slate-200 flex items-center justify-between shadow-2xs">
                                    <div class="text-xs text-slate-500">
                                        <span class="font-semibold text-slate-700">Standard Requester</span> — No executive or HOD approval cards assigned.
                                    </div>
                                    <span class="text-[10px] text-slate-400 font-medium bg-slate-100 px-2 py-0.5 rounded-md">Requester Only</span>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Modal Footer (Fixed at Bottom) -->
                <div class="p-4 sm:p-5 bg-slate-50 border-t border-slate-100 flex items-center justify-between shrink-0">
                    <span class="text-[11px] text-slate-400 hidden sm:inline">Changes take effect immediately upon saving.</span>
                    <div class="flex items-center space-x-2 ml-auto">
                        <button type="button" @click="editUserModal = false" class="px-4 py-2 text-xs text-slate-600 font-semibold hover:bg-slate-200/70 rounded-xl transition cursor-pointer">Cancel</button>
                        <button type="submit" class="px-6 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs rounded-xl shadow-xs transition cursor-pointer flex items-center space-x-1.5">
                            <span>💾</span>
                            <span>Save Changes</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    </template>


</div>
@endsection
