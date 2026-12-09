@include('partials.voice-player-script')
<script>
function tmaApp() {
    return {
        loading: true,
        authState: 'unlinked', // 'unlinked', 'authenticated', 'web_login_required', 'suspended'
        suspendedMessage: '',
        hasPendingRequest: false,
        pendingEmployeeCode: '',
        telegramUser: {},
        currentUser: {},
        linkEmployeeCode: '',
        linkError: '',
        submittingLink: false,
        isBrowserDevMode: false,

        // Direct Web Login State
        webLoginIdentifier: '',
        webLoginPassword: '',
        webLoginError: '',
        loggingIn: false,

        // Image Lightbox State
        showLightbox: false,
        lightboxUrl: '',
        lightboxFilename: '',
        lightboxDownloadUrl: '',

        // Logout Confirmation Modal State
        showLogoutModal: false,

        // Multi-View Navigation Stack ('home', 'category_select', 'new_ticket_form', 'tickets_list')
        currentView: 'home',
        categorySearchQuery: '',
        ticketSearchQuery: '',

        // Tabs & Tickets (Filtered by 'open', 'in_progress', 'resolved', 'all')
        currentTab: 'open',
        activeTickets: [],
        historyTickets: [],
        approvalTickets: [],
        approvedTickets: [],
        activeCount: 0,
        historyCount: 0,
        pendingApprovalsCount: 0,
        loadingTickets: false,
        loadingFormData: false,

        // UI Localization (i18n)
        locale: localStorage.getItem('cbvh_tma_locale') || 'en',

        toggleLocale() {
            this.locale = this.locale === 'en' ? 'km' : 'en';
            try {
                localStorage.setItem('cbvh_tma_locale', this.locale);
            } catch (e) {}
        },

        t(key, fallback = '') {
            const dict = window.tmaI18n || {};
            if (dict[this.locale] && dict[this.locale][key] !== undefined) {
                return dict[this.locale][key];
            }
            if (dict['en'] && dict['en'][key] !== undefined) {
                return dict['en'][key];
            }
            return fallback || key;
        },

        formatStatus(status) {
            if (!status) return '';
            const key = 'status_' + status.toLowerCase().replace(/\s+/g, '_');
            return this.t(key, status.replace(/_/g, ' '));
        },

        formatPriority(priority) {
            if (!priority) return '';
            const key = 'priority_' + priority.toLowerCase();
            return this.t(key, priority);
        },

        formatType(type) {
            if (type === 'service_request') return this.t('type_service_request', 'Service Request');
            if (type === 'incident') return this.t('type_incident', 'Incident');
            return type;
        },

        getCategoryName(cat) {
            if (!cat) return '';
            if (typeof cat === 'string') return cat;
            if (this.locale === 'km') {
                if (cat.name_km && cat.name_km.trim()) return cat.name_km.trim();
                const n = (cat.name || '').toLowerCase();
                if (n.includes('account') || n.includes('access')) return 'គណនី & សិទ្ធិចូលប្រព័ន្ធ';
                if (n.includes('pos') || n.includes('cashier')) return 'ប្រព័ន្ធ POS & កុងទ័រគិតលុយ';
                if (n.includes('hardware') || n.includes('equipment')) return 'កុំព្យូទ័រ & ឧបករណ៍បច្ចេកវិទ្យា';
                if (n.includes('software') || n.includes('application')) return 'កម្មវិធីកុំព្យូទ័រ & អាជ្ញាប័ណ្ណ';
                if (n.includes('email') || n.includes('collaboration')) return 'អ៊ីមែល & Microsoft 365';
                if (n.includes('network') || n.includes('connectivity') || n.includes('internet')) return 'ប្រព័ន្ធបណ្តាញ & អ៊ីនធឺណិត';
                if (n.includes('business') || n.includes('erp')) return 'ប្រព័ន្ធគ្រប់គ្រងអាជីវកម្ម (ERP)';
                if (n.includes('facility') || n.includes('cctv') || n.includes('phone') || n.includes('other')) return 'សេវា IT ផ្សេងៗ & បន្ទប់ប្រជុំ';
                if (n.includes('procurement') || n.includes('service request')) return 'សំណើស្នើសុំឧបករណ៍ & អាជ្ញាប័ណ្ណ';
            }
            return cat.name || '';
        },

        get isHod() {
            if (this.currentUser && this.currentUser.id) {
                return !!(
                    this.currentUser.is_hod ||
                    this.currentUser.is_approver ||
                    (Array.isArray(this.currentUser.roles) && this.currentUser.roles.some(r => ['hod', 'system_admin'].includes(r)))
                );
            }
            return false;
        },

        get greetingName() {
            if (!this.currentUser?.name) return 'Colleague';
            const parts = this.currentUser.name.trim().split(/\s+/);
            return parts[0] || this.currentUser.name;
        },

        get userDepartment() {
            return this.currentUser?.department || this.formData?.user?.department_name || '';
        },

        get userBranch() {
            return this.currentUser?.branch || this.formData?.user?.branch_name || '';
        },

        get userBranchCode() {
            return this.currentUser?.branch_code || this.formData?.user?.branch_code || '';
        },

        get openCount() {
            return (this.activeTickets || []).filter(t => ['pending_approval', 'submitted', 'assigned', 'clarifying', 'reopened'].includes(t.status)).length;
        },

        get inProgressCount() {
            return (this.activeTickets || []).filter(t => ['in_progress', 'blocked', 'pending_confirmation'].includes(t.status)).length;
        },

        get resolvedCount() {
            return this.historyCount || (this.historyTickets || []).length;
        },

        get allCount() {
            return this.openCount + this.inProgressCount + this.resolvedCount;
        },

        get openTickets() {
            const statuses = ['pending_approval', 'submitted', 'assigned', 'clarifying', 'reopened'];
            return (this.activeTickets || []).filter(t => statuses.includes(t.status));
        },

        get inProgressTickets() {
            const statuses = ['in_progress', 'blocked', 'pending_confirmation'];
            return (this.activeTickets || []).filter(t => statuses.includes(t.status));
        },

        get resolvedTickets() {
            return this.historyTickets || [];
        },

        get allTickets() {
            const list = [...(this.activeTickets || []), ...(this.historyTickets || [])];
            return list.sort((a, b) => new Date(b.created_at || 0) - new Date(a.created_at || 0));
        },

        get currentList() {
            if (this.currentTab === 'open') return this.openTickets;
            if (this.currentTab === 'in_progress') return this.inProgressTickets;
            if (this.currentTab === 'resolved' || this.currentTab === 'history') return this.resolvedTickets;
            if (this.currentTab === 'approvals') return this.approvalTickets;
            if (this.currentTab === 'active') return this.activeTickets;
            return this.allTickets;
        },

        filterTickets(list) {
            if (!this.ticketSearchQuery || !this.ticketSearchQuery.trim()) {
                return list || [];
            }
            const q = this.ticketSearchQuery.toLowerCase().trim();
            return (list || []).filter(t => {
                const code = (t.ticket_code || t.ticket_number || '').toLowerCase();
                const subj = (t.subject || '').toLowerCase();
                const desc = (t.description || '').toLowerCase();
                const cat = (t.category_name || t.category?.name || '').toLowerCase();
                const reqName = (t.requester_name || t.requester?.name || '').toLowerCase();
                const reqDept = (t.requester_dept || t.requester?.department || '').toLowerCase();
                const tech = (t.technician_name || t.assigned_to?.name || '').toLowerCase();
                const status = (t.status || '').toLowerCase();
                const formattedStatus = (this.formatStatus(t.status) || '').toLowerCase();
                const type = (t.ticket_type || '').toLowerCase();
                return code.includes(q) ||
                       subj.includes(q) ||
                       desc.includes(q) ||
                       cat.includes(q) ||
                       reqName.includes(q) ||
                       reqDept.includes(q) ||
                       tech.includes(q) ||
                       status.includes(q) ||
                       formattedStatus.includes(q) ||
                       type.includes(q);
            });
        },

        get filteredCurrentList() {
            return this.filterTickets(this.currentList);
        },

        get filteredApprovalTickets() {
            return this.filterTickets(this.approvalTickets);
        },

        get filteredApprovedTickets() {
            return this.filterTickets(this.approvedTickets);
        },

        get selectedParentCategory() {
            return (this.formData.categories || []).find(c => c.id == this.formParentCatId);
        },

        get filteredCategoryList() {
            const targetType = this.formTicketType === 'service_request' ? 'service_request' : 'incident_issue';
            const list = (this.formData.categories || []).filter(c => c.type === targetType && c.is_active !== false);
            if (!this.categorySearchQuery || !this.categorySearchQuery.trim()) {
                return list;
            }
            const q = this.categorySearchQuery.toLowerCase().trim();
            return list.filter(c => {
                const nameMatch = (c.name || '').toLowerCase().includes(q);
                const nameKmMatch = (c.name_km || '').toLowerCase().includes(q);
                const subMatch = (c.children || []).some(sub => (sub.name || '').toLowerCase().includes(q) || (sub.name_km || '').toLowerCase().includes(q));
                const subtitleMatch = this.getCategorySubtitle(c).toLowerCase().includes(q);
                return nameMatch || nameKmMatch || subMatch || subtitleMatch;
            });
        },

        // Detail Modal & Chat
        activeTicketModal: false,
        showTicketInfo: false,
        selectedTicket: null,
        showFullStepper: false,
        messages: [],
        replyText: '',
        replyFiles: [],
        sendingReply: false,
        replyError: '',
        isRecording: false,
        recordingSeconds: 0,
        mediaRecorder: null,
        audioChunks: [],
        recordingStream: null,
        recordingTimer: null,
        isReplyFocused: false,
        isNearBottom: true,
        showScrollBottomBtn: false,
        hasNewIncomingMessage: false,
        showReopenPrompt: false,
        reopenReason: '',
        confirmingAction: false,
        chatPollTimer: null,
        listPollTimer: null,

        // New Ticket Form State
        newTicketModal: false,
        formTicketType: 'service_request', // 'incident' or 'service_request'
        formData: { branches: [], categories: [] },
        formBranchId: '',
        formParentCatId: '',
        filteredSubcategories: [],
        formSubCatId: '',
        formPriority: 'medium',
        formSubject: '',
        formDescription: '',
        formAttachments: [],
        submittingTicket: false,
        formError: '',

        // Approval Actions
        showApprovePrompt: false,
        showRejectPrompt: false,
        showEscalatePrompt: false,
        showForwardPrompt: false,
        approvalComment: '',
        rejectionReason: '',
        escalateComment: '',
        escalateTargetUserId: '',
        forwardComment: '',
        forwardTargetUserId: '',
        actioningApproval: false,

        get filteredParentCategories() {
            const targetType = this.formTicketType === 'service_request' ? 'service_request' : 'incident_issue';
            return (this.formData.categories || []).filter(c => c.type === targetType);
        },

        startIncidentFlow() {
            this.formTicketType = 'incident';
            this.categorySearchQuery = '';
            this.formParentCatId = '';
            this.filteredSubcategories = [];
            this.formSubCatId = '';
            this.formSubject = '';
            this.formDescription = '';
            this.formAttachments = [];
            this.formError = '';
            this.currentView = 'category_select';
            this.updateBackButton();
            if (!this.formData?.categories?.length) this.loadFormData();
        },

        startServiceRequestFlow() {
            this.formTicketType = 'service_request';
            this.categorySearchQuery = '';
            this.formParentCatId = '';
            this.filteredSubcategories = [];
            this.formSubCatId = '';
            this.formSubject = '';
            this.formDescription = '';
            this.formAttachments = [];
            this.formError = '';
            this.currentView = 'category_select';
            this.updateBackButton();
            if (!this.formData?.categories?.length) this.loadFormData();
        },

        selectCategory(cat) {
            this.formParentCatId = cat.id;
            this.filteredSubcategories = cat.children || [];

            // Auto-set subcategory to "Other" / optional as requested
            const otherSub = (this.filteredSubcategories || []).find(sub =>
                sub.name.toLowerCase().includes('other') || sub.name.toLowerCase().includes('unlisted')
            );
            if (otherSub) {
                this.formSubCatId = otherSub.id;
            } else if (this.filteredSubcategories.length > 0) {
                this.formSubCatId = this.filteredSubcategories[0].id;
            } else {
                this.formSubCatId = cat.id;
            }

            this.formPriority = cat.default_priority || 'medium';
            this.currentView = 'new_ticket_form';
            this.updateBackButton();
        },

        scrollToTop() {
            window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
            document.documentElement.scrollTop = 0;
            document.body.scrollTop = 0;
        },

        openTicketsListTab(tab = 'open') {
            this.currentTab = tab;
            this.ticketSearchQuery = '';
            this.currentView = 'tickets_list';
            this.updateBackButton();
            this.scrollToTop();
            this.$nextTick(() => this.scrollToTop());
            setTimeout(() => this.scrollToTop(), 40);
        },

        openApprovalsList() {
            this.currentTab = 'approvals';
            this.ticketSearchQuery = '';
            this.currentView = 'tickets_list';
            this.updateBackButton();
            this.scrollToTop();
            this.$nextTick(() => this.scrollToTop());
            setTimeout(() => this.scrollToTop(), 40);
        },

        removeTicketFile(idx) {
            this.formAttachments.splice(idx, 1);
        },

        getCategorySubtitle(cat) {
            if (!cat || !cat.name) return this.t('select_category_desc', 'Select to view options');

            // 1. If category has custom configured descriptions in DB, use them!
            if (this.locale === 'km' && cat.description_km) {
                return cat.description_km;
            }
            if (cat.description) {
                return cat.description;
            }

            // 2. Intelligent fallback based on name
            const n = (cat.name || '').toLowerCase();
            if (this.locale === 'km') {
                if (n.includes('account') || n.includes('access')) return 'បង្កើតគណនីថ្មី សិទ្ធិចូលប្រព័ន្ធ ឬប្តូរសិទ្ធិប្រើប្រាស់';
                if (n.includes('pos') || n.includes('cashier')) return 'ម៉ាស៊ីនព្រីនវិក្កយបត្រ ស្កេនបាកូដ ថតលុយ ឬស្ថានីយ POS';
                if (n.includes('hardware') || n.includes('equipment')) return 'កុំព្យូទ័រយួរដៃ លើតុ ម៉ាស៊ីនព្រីន និងឧបករណ៍បច្ចេកវិទ្យា';
                if (n.includes('software') || n.includes('application')) return 'ការដំឡើងកម្មវិធី ស្នើសុំអាជ្ញាប័ណ្ណ ឬការចូលប្រើប្រាស់';
                if (n.includes('email') || n.includes('collaboration')) return 'អ៊ីមែល Microsoft 365, Teams, SharePoint';
                if (n.includes('network') || n.includes('connectivity') || n.includes('internet')) return 'ប្រព័ន្ធបណ្តាញ Wi-Fi, VPN, និងអ៊ីនធឺណិត';
                if (n.includes('business') || n.includes('erp')) return 'ប្រព័ន្ធ Business Central, POS, RFID, Humica, IQ, Bio-Start';
                if (n.includes('facility') || n.includes('cctv') || n.includes('phone')) return 'បន្ទប់ប្រជុំ កាមេរ៉ាសុវត្ថិភាព ទូរស័ព្ទ និងសេវាទូទៅ';
                if (n.includes('other')) return 'សំណួរទូទៅ និងសេវាផ្សេងៗដែលមិនមានក្នុងបញ្ជី';
                if (n.includes('procurement') || n.includes('service')) return 'ស្នើសុំកុំព្យូទ័រថ្មី បរិក្ខារ IT និងការបញ្ជាក់លក្ខណៈបច្ចេកទេស';
                return 'ជ្រើសរើសប្រភេទសេវាកម្មដើម្បីបន្ត';
            }
            if (n.includes('account') || n.includes('access')) return 'New account, system access, permission change';
            if (n.includes('pos') || n.includes('cashier')) return 'Receipt printer, barcode scanner, cash drawer, terminal';
            if (n.includes('hardware') || n.includes('equipment')) return 'Laptop, desktop, printer, network device, etc.';
            if (n.includes('software') || n.includes('application')) return 'Software installation, license request, application access';
            if (n.includes('email') || n.includes('collaboration')) return 'Email, Microsoft 365, Teams, SharePoint';
            if (n.includes('network') || n.includes('connectivity') || n.includes('internet')) return 'Network, Wi-Fi, VPN, internet';
            if (n.includes('business') || n.includes('erp')) return 'Business Central, POS, RFID, Humica, IQ, Bio-Start, etc.';
            if (n.includes('facility') || n.includes('cctv') || n.includes('phone')) return 'Meeting room, CCTV, phone, general services';
            if (n.includes('other')) return 'General requests, unlisted issues, other inquiries';
            if (n.includes('procurement') || n.includes('service')) return 'Hardware procurement, IT asset spec recommendation';
            return 'Select category and proceed';
        },

        getCategoryIconStyle(cat) {
            const c = cat?.icon_color;
            if (!c) return '';
            if (c.startsWith('#') || c.startsWith('rgb') || c.startsWith('hsl')) {
                return `background-color: ${c} !important;`;
            }
            const hexMap = {
                'cbvh-brown': '#A16B54',
                'gold': '#D4AF37',
                'champagne': '#FAF4E3',
                'cream': '#FCF8ED',
                'rose-gold': '#B76E79',
                'bronze': '#8C6239',
                'emerald': '#10B981',
                'teal': '#14B8A6',
                'cyan': '#06B6D4',
                'sky': '#0284C7',
                'blue': '#2563EB',
                'indigo': '#4F46E5',
                'violet': '#7C3AED',
                'purple': '#9333EA',
                'fuchsia': '#C026D3',
                'pink': '#EC4899',
                'rose': '#F43F5E',
                'red': '#DC2626',
                'orange': '#EA580C',
                'amber': '#F59E0B',
                'yellow': '#EAB308',
                'lime': '#84CC16',
                'green': '#16A34A',
                'slate': '#475569',
                'zinc': '#27272A',
                'dark-navy': '#0F172A',
                'white': '#FFFFFF',
            };
            if (hexMap[c.toLowerCase()]) {
                return `background-color: ${hexMap[c.toLowerCase()]} !important;`;
            }
            return '';
        },

        getCategoryIconTextColor(cat) {
            const c = cat?.icon_color;
            if (!c) return 'text-white';
            const light = ['#ffffff', '#faf4e3', '#fcf8ed', '#f1f5f9', '#eab308', 'white', 'champagne', 'cream', 'yellow'];
            if (light.includes(c.toLowerCase())) {
                return 'text-slate-800 border border-slate-200';
            }
            if (c.startsWith('#') && (c.length === 7 || c.length === 4)) {
                let hex = c.slice(1);
                if (hex.length === 3) hex = hex.split('').map(x => x + x).join('');
                const r = parseInt(hex.substring(0, 2), 16);
                const g = parseInt(hex.substring(2, 4), 16);
                const b = parseInt(hex.substring(4, 6), 16);
                const lum = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
                if (lum > 0.65) {
                    return 'text-slate-800 border border-slate-200';
                }
            }
            return 'text-white';
        },

        getCategoryIconBg(cat) {
            const c = cat?.icon_color;
            if (c) {
                if (c.startsWith('#') || c.startsWith('rgb') || c.startsWith('hsl')) {
                    return '';
                }
                const colorMap = {
                    emerald: 'bg-emerald-500',
                    blue: 'bg-blue-600',
                    sky: 'bg-sky-600',
                    indigo: 'bg-indigo-600',
                    purple: 'bg-purple-600',
                    amber: 'bg-amber-500',
                    rose: 'bg-rose-500',
                    slate: 'bg-slate-600',
                };
                if (colorMap[c]) return colorMap[c];
                if (c.startsWith('bg-')) return c;
                return '';
            }

            // 2. Intelligent fallback
            const n = (cat?.name || '').toLowerCase();
            if (n.includes('email')) return 'bg-rose-500';
            if (n.includes('network') || n.includes('connectivity') || n.includes('internet')) return 'bg-emerald-500';
            if (n.includes('hardware') || n.includes('equipment')) return 'bg-sky-600';
            if (n.includes('software') || n.includes('application')) return 'bg-blue-500';
            if (n.includes('business') || n.includes('erp')) return 'bg-blue-600';
            if (n.includes('facility') || n.includes('cctv') || n.includes('phone')) return 'bg-amber-500';
            if (n.includes('other')) return 'bg-slate-600';
            if (n.includes('pos') || n.includes('cashier')) return 'bg-sky-700';
            if (n.includes('procurement') || (n.includes('service') && !n.includes('hardware'))) return 'bg-indigo-600';
            return 'bg-blue-600';
        },

        initApp() {
            // Strictly enforce Solid Light Mode on iOS/Android regardless of phone theme
            const enforceLightMode = () => {
                try {
                    document.documentElement.classList.remove('dark');
                    document.documentElement.style.colorScheme = 'light';
                    if (document.body) {
                        document.body.classList.remove('dark');
                        document.body.style.colorScheme = 'light';
                        document.body.style.backgroundColor = '#f8fafc';
                        document.body.style.color = '#0f172a';
                    }
                } catch (e) {}
            };
            enforceLightMode();

            // Scroll to the very top whenever the active view changes
            this.$watch('currentView', () => {
                this.scrollToTop();
                this.$nextTick(() => this.scrollToTop());
                setTimeout(() => this.scrollToTop(), 40);
            });

            const tg = window.Telegram?.WebApp;
            if (tg) {
                tg.ready();
                tg.expand();
                tg.enableClosingConfirmation();
                try {
                    if (typeof tg.disableVerticalSwipes === 'function' && (!tg.isVersionAtLeast || tg.isVersionAtLeast('7.7'))) {
                        tg.disableVerticalSwipes();
                    }
                } catch (e) {}

                // Edge-to-edge fullscreen on mobile Telegram (Bot API 8.0+) with safe-area syncing
                const syncSafeAreas = () => {
                    try {
                        const root = document.documentElement.style;
                        if (tg.safeAreaInset) {
                            root.setProperty('--cbvh-safe-top', (tg.safeAreaInset.top || 0) + 'px');
                            root.setProperty('--cbvh-safe-bottom', (tg.safeAreaInset.bottom || 0) + 'px');
                        }
                        if (tg.contentSafeAreaInset) {
                            root.setProperty('--cbvh-content-safe-top', (tg.contentSafeAreaInset.top || 0) + 'px');
                        }
                    } catch (e) {}
                };
                syncSafeAreas();

                try {
                    if (typeof tg.onEvent === 'function') {
                        tg.onEvent('safeAreaChanged', syncSafeAreas);
                        tg.onEvent('contentSafeAreaChanged', syncSafeAreas);
                        tg.onEvent('fullscreenChanged', syncSafeAreas);
                        tg.onEvent('viewportChanged', syncSafeAreas);
                    }
                } catch (e) {}

                try {
                    if (typeof tg.isVersionAtLeast === 'function' && tg.isVersionAtLeast('8.0') && typeof tg.requestFullscreen === 'function') {
                        const mobilePlatforms = ['ios', 'android', 'android_x'];
                        if (mobilePlatforms.includes(tg.platform)) {
                            if (!tg.isFullscreen) {
                                tg.requestFullscreen();
                                setTimeout(syncSafeAreas, 150);
                            }
                        }
                    }
                } catch (e) {}
                try {
                    tg.setHeaderColor('#ffffff');
                    tg.setBackgroundColor('#f8fafc');
                    tg.onEvent('themeChanged', () => {
                        enforceLightMode();
                        try {
                            tg.setHeaderColor('#ffffff');
                            tg.setBackgroundColor('#f8fafc');
                        } catch (e) {}
                    });
                } catch (e) {}

                // Hook up Telegram Native BackButton (for iPhone & Android)
                try {
                    if (tg.BackButton) {
                        tg.BackButton.onClick(() => {
                            this.handleBackButtonClick();
                        });
                    }
                } catch (e) {}
            }

            // Sync Telegram BackButton with active modals and view stack
            try {
                this.$watch('currentView', () => this.updateBackButton());
                this.$watch('activeTicketModal', () => this.updateBackButton());
                this.$watch('showTicketInfo', () => this.updateBackButton());
                this.$watch('showLightbox', () => this.updateBackButton());
                this.$watch('showLogoutModal', () => this.updateBackButton());
            } catch (e) {}

            // Immediately hydrate cached user profile so name & department render in 0ms
            try {
                const cachedUser = localStorage.getItem('cbvh_tma_current_user');
                if (cachedUser) this.currentUser = JSON.parse(cachedUser);
            } catch (e) {}

            // Clean up any obsolete cached ticket keys that might have mixed active & history
            try {
                localStorage.removeItem('cbvh_tma_tickets');
            } catch (e) {}

            // Immediately hydrate cached categories/branches so dropdowns are available in 0ms
            try {
                const cachedForm = localStorage.getItem('cbvh_tma_form_data');
                if (cachedForm) {
                    const parsed = JSON.parse(cachedForm);
                    if (parsed.branches?.length && parsed.categories?.length) {
                        this.formData = parsed;
                        if (parsed.branches.length > 0) {
                            this.formBranchId = parsed.user?.branch_id || parsed.branches[0].id;
                        }
                    }
                }
            } catch (e) {}

            // Immediately hydrate cached tickets and counts so the UI renders instantly with 0ms delay!
            try {
                const cachedActive = localStorage.getItem('cbvh_tma_active_tickets');
                if (cachedActive) this.activeTickets = JSON.parse(cachedActive);

                const cachedHistory = localStorage.getItem('cbvh_tma_history_tickets');
                if (cachedHistory) this.historyTickets = JSON.parse(cachedHistory);

                const cachedCounts = localStorage.getItem('cbvh_tma_counts');
                if (cachedCounts) {
                    const parsedCounts = JSON.parse(cachedCounts);
                    this.activeCount = parsedCounts.active ?? this.activeTickets.length;
                    this.historyCount = parsedCounts.history ?? this.historyTickets.length;
                    this.pendingApprovalsCount = parsedCounts.approvals ?? 0;
                }
            } catch (e) {}

            // If user navigates away or refreshes while inside chat modal, clear presence immediately
            window.addEventListener('beforeunload', () => {
                if (this.selectedTicket?.id && this.activeTicketModal) {
                    const token = document.querySelector('meta[name="csrf-token"]')?.content;
                    const blob = new Blob([JSON.stringify({ _token: token })], { type: 'application/json' });
                    navigator.sendBeacon(`/tma/api/tickets/${this.selectedTicket.id}/leave`, blob);
                }
            });

            this.checkAuth();
            this.loadFormData();
            this.startListPolling();
        },

        startListPolling() {
            if (this.listPollTimer) clearInterval(this.listPollTimer);
            this.listPollTimer = setInterval(() => {
                if (!this.activeTicketModal && this.authState === 'authenticated') {
                    this.loadTickets(true);
                }
            }, 4000);
        },

        openLightbox(url, name, downloadUrl) {
            this.lightboxUrl = url;
            this.lightboxFilename = name;
            this.lightboxDownloadUrl = downloadUrl;
            this.showLightbox = true;
        },

        checkAuth() {
            this.loading = true;
            const initData = window.Telegram?.WebApp?.initData || '';

            // Check if opening in standard browser without Telegram
            if (!initData) {
                this.isBrowserDevMode = true;
            }

            fetch('/tma/api/auth', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ init_data: initData })
            })
            .then(async res => {
                const data = await res.json();
                this.loading = false;
                if (res.status === 403 || data.status === 'suspended') {
                    this.authState = 'suspended';
                    this.suspendedMessage = data.message || data.error || 'Your account has been suspended by an administrator.';
                    if (data.telegram_user) this.telegramUser = data.telegram_user;
                    this.currentUser = {};
                    return;
                }
                if (data.status === 'authenticated') {
                    this.authState = 'authenticated';
                    this.currentUser = data.user;
                    try { localStorage.setItem('cbvh_tma_current_user', JSON.stringify(data.user)); } catch (e) {}
                    this.loadTickets();
                    this.loadFormData();
                } else if (data.status === 'unlinked') {
                    this.authState = 'unlinked';
                    this.hasPendingRequest = data.has_pending_request;
                    this.pendingEmployeeCode = data.pending_request?.employee_code || '';
                    this.telegramUser = data.telegram_user || {};
                } else if (data.status === 'web_login_required') {
                    this.authState = 'web_login_required';
                }
            })
            .catch(() => {
                this.loading = false;
                this.authState = 'web_login_required';
            });
        },

        submitWebLogin() {
            this.loggingIn = true;
            this.webLoginError = '';

            fetch('/tma/api/login', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    login: this.webLoginIdentifier,
                    password: this.webLoginPassword,
                    remember: true
                })
            })
            .then(async res => {
                const data = await res.json();
                this.loggingIn = false;
                if (!res.ok) {
                    if (res.status === 403 && data.status === 'suspended') {
                        this.authState = 'suspended';
                        this.suspendedMessage = data.error || data.message || 'Your account has been suspended by an administrator.';
                        return;
                    }
                    this.webLoginError = data.error || 'Login failed. Please check credentials.';
                } else {
                    this.authState = 'authenticated';
                    this.currentUser = data.user;
                    try { localStorage.setItem('cbvh_tma_current_user', JSON.stringify(data.user)); } catch (e) {}
                    this.webLoginPassword = '';
                    this.loadTickets();
                    this.loadFormData();
                }
            })
            .catch(() => {
                this.loggingIn = false;
                this.webLoginError = 'Network error. Please try again.';
            });
        },

        logout() {
            this.showLogoutModal = true;
            this.updateBackButton();
            if (window.Telegram?.WebApp?.HapticFeedback) {
                window.Telegram.WebApp.HapticFeedback.impactOccurred('medium');
            }
        },

        executeLogout() {
            this.cancelVoiceRecording();
            window.__cbvhVoiceEngine?.stopOthers(null);
            this.stopChatPolling();
            this.showLogoutModal = false;
            this.updateBackButton();
            if (window.Telegram?.WebApp?.HapticFeedback) {
                window.Telegram.WebApp.HapticFeedback.notificationOccurred('success');
            }

            fetch('/tma/api/logout', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                }
            })
            .then(res => res.json())
            .then(data => {
                if (data && data.csrf_token) {
                    const meta = document.querySelector('meta[name="csrf-token"]');
                    if (meta) meta.setAttribute('content', data.csrf_token);
                }
            })
            .catch(() => {})
            .finally(() => {
                this.currentUser = {};
                this.activeTickets = [];
                this.historyTickets = [];
                this.approvalTickets = [];
                this.activeCount = 0;
                this.historyCount = 0;
                this.pendingApprovalsCount = 0;
                try {
                    localStorage.removeItem('cbvh_tma_current_user');
                    localStorage.removeItem('cbvh_tma_active_tickets');
                    localStorage.removeItem('cbvh_tma_history_tickets');
                    localStorage.removeItem('cbvh_tma_counts');
                    localStorage.removeItem('cbvh_tma_form_data');
                } catch (e) {}

                this.currentView = 'home';
                this.authState = 'web_login_required';
                this.updateBackButton();
            });
        },

        devLogin(empCode) {
            this.loading = true;
            fetch('/tma/api/auth', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ dev_employee_code: empCode })
            })
            .then(async res => {
                const data = await res.json();
                this.loading = false;
                if (res.status === 403 || data.status === 'suspended') {
                    this.authState = 'suspended';
                    this.suspendedMessage = data.message || 'Your account has been suspended by an administrator.';
                    this.currentUser = {};
                    return;
                }
                if (data.status === 'authenticated') {
                    this.authState = 'authenticated';
                    this.currentUser = data.user;
                    try { localStorage.setItem('cbvh_tma_current_user', JSON.stringify(data.user)); } catch (e) {}
                    this.loadTickets();
                    this.loadFormData();
                }
            });
        },

        submitLinkRequest() {
            this.submittingLink = true;
            this.linkError = '';

            const initData = window.Telegram?.WebApp?.initData || '';

            fetch('/tma/api/link-request', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    init_data: initData,
                    telegram_id: this.telegramUser.id || 123456789,
                    telegram_username: this.telegramUser.username || null,
                    first_name: this.telegramUser.first_name || '',
                    last_name: this.telegramUser.last_name || '',
                    employee_code: this.linkEmployeeCode
                })
            })
            .then(async res => {
                const data = await res.json();
                this.submittingLink = false;
                if (!res.ok) {
                    this.linkError = data.error || 'Failed to submit link request';
                } else {
                    this.hasPendingRequest = true;
                    this.pendingEmployeeCode = data.employee_code;
                }
            })
            .catch(() => {
                this.submittingLink = false;
                this.linkError = 'Network error. Please try again.';
            });
        },

        switchTab(tab) {
            this.currentTab = tab;
            // 0.0ms instant tab change! Active and History tickets are completely separated arrays.
        },

        loadTickets(silent = false) {
            if (!silent && this.activeTickets.length === 0 && this.historyTickets.length === 0) {
                this.loadingTickets = true;
            }
            fetch(`/tma/api/tickets?_t=${Date.now()}`, {
                headers: {
                    'Accept': 'application/json',
                    'Cache-Control': 'no-cache'
                }
            })
            .then(async res => {
                if (res.status === 403) {
                    const data = await res.json().catch(() => ({}));
                    this.loadingTickets = false;
                    if (data.status === 'suspended') {
                        this.authState = 'suspended';
                        this.suspendedMessage = data.message || 'Your account has been suspended by an administrator.';
                        this.activeTickets = [];
                        this.historyTickets = [];
                    }
                    return;
                }
                if (!res.ok) {
                    this.loadingTickets = false;
                    return;
                }
                const data = await res.json();
                this.loadingTickets = false;
                if (data.status === 'suspended') {
                    this.authState = 'suspended';
                    this.suspendedMessage = data.message || 'Your account has been suspended by an administrator.';
                    this.activeTickets = [];
                    this.historyTickets = [];
                    return;
                }
                this.activeTickets = data.active || [];
                this.historyTickets = data.history || [];
                this.approvalTickets = data.approvals || [];
                this.approvedTickets = data.approved_by_me || [];

                this.activeCount = data.active_count ?? this.activeTickets.length;
                this.historyCount = data.history_count ?? this.historyTickets.length;
                this.pendingApprovalsCount = data.pending_approvals_count ?? 0;

                if (data.is_hod && this.currentUser) {
                    this.currentUser.is_hod = true;
                }

                try {
                    localStorage.setItem('cbvh_tma_active_tickets', JSON.stringify(this.activeTickets));
                    localStorage.setItem('cbvh_tma_history_tickets', JSON.stringify(this.historyTickets));
                    localStorage.setItem('cbvh_tma_counts', JSON.stringify({
                        active: this.activeCount,
                        history: this.historyCount,
                        approvals: this.pendingApprovalsCount
                    }));
                } catch (e) {}
            })
            .catch(() => {
                this.loadingTickets = false;
            });
        },

        openTicketDetail(id) {
            fetch(`/tma/api/tickets/${id}`, {
                headers: { 'Accept': 'application/json' }
            })
            .then(res => {
                if (res.status === 403) {
                    return res.json().then(data => {
                        if (data.status === 'suspended') {
                            this.suspendedMessage = data.message || 'Your account has been suspended by an administrator.';
                            this.authState = 'suspended';
                            this.activeTicketModal = false;
                        }
                        throw new Error('Forbidden');
                    });
                }
                if (!res.ok) throw new Error('Network error');
                return res.json();
            })
            .then(data => {
                this.selectedTicket = data.ticket;
                this.messages = data.messages || [];
                this.showApprovePrompt = false;
                this.showRejectPrompt = false;
                this.showEscalatePrompt = false;
                this.showForwardPrompt = false;
                this.approvalComment = '';
                this.rejectionReason = '';
                this.escalateComment = '';
                this.escalateTargetUserId = '';
                this.forwardComment = '';
                this.forwardTargetUserId = '';
                this.showFullStepper = false;
                this.showTicketInfo = false;
                this.activeTicketModal = true;
                this.isNearBottom = true;
                this.showScrollBottomBtn = false;
                this.hasNewIncomingMessage = false;
                this.updateBackButton();
                this.scrollToBottom(true);
                this.startChatPolling(id);
            })
            .catch(err => {
                if (this.authState !== 'suspended') {
                    if (window.Telegram?.WebApp?.showAlert) {
                        window.Telegram.WebApp.showAlert('Unable to load ticket details. Please check your connection and try again.');
                    } else {
                        alert('Unable to load ticket details. Please check your connection and try again.');
                    }
                }
            });
        },

        startChatPolling(id) {
            this.stopChatPolling();
            this.chatPollTimer = setInterval(() => {
                if (!this.activeTicketModal || !this.selectedTicket || this.selectedTicket.id !== id) {
                    this.stopChatPolling();
                    return;
                }

                fetch(`/tma/api/tickets/${id}?_t=${Date.now()}`, {
                    headers: {
                        'Accept': 'application/json',
                        'Cache-Control': 'no-cache'
                    }
                })
                .then(res => {
                    if (!res.ok) return null;
                    return res.json();
                })
                .then(data => {
                    if (!data || !data.ticket) return;
                    if (!this.activeTicketModal || !this.selectedTicket || this.selectedTicket.id !== id) return;
                    const prevCount = this.messages ? this.messages.length : 0;
                    const incoming = data.messages || [];
                    const newCount = incoming.length;
                    this.selectedTicket = data.ticket;
                    if (newCount > prevCount) {
                        const existingIds = new Set((this.messages || []).map(m => m.id));
                        incoming.forEach(m => {
                            if (!existingIds.has(m.id)) this.messages.push(m);
                        });
                    } else if (newCount < prevCount) {
                        this.messages = incoming;
                    }
                    if (newCount > prevCount) {
                        if (this.isNearBottom) {
                            this.scrollToBottom(true, true);
                        } else {
                            this.hasNewIncomingMessage = true;
                        }
                    }
                })
                .catch(() => {});
            }, 2500);
        },

        stopChatPolling() {
            if (this.chatPollTimer) {
                clearInterval(this.chatPollTimer);
                this.chatPollTimer = null;
            }
        },

        closeTicketModal() {
            const ticketId = this.selectedTicket ? this.selectedTicket.id : null;
            this.cancelVoiceRecording();
            window.__cbvhVoiceEngine?.stopOthers(null);
            this.dismissKeyboard();
            this.stopChatPolling();
            this.showTicketInfo = false;
            this.activeTicketModal = false;
            this.selectedTicket = null;
            this.updateBackButton();
            this.replyText = '';
            this.replyFiles = [];
            const ci = document.getElementById('chatTextInput');
            if (ci) ci.style.height = '';
            this.showReopenPrompt = false;
            this.showApprovePrompt = false;
            this.showRejectPrompt = false;
            this.showEscalatePrompt = false;
            this.showForwardPrompt = false;

            // Immediately clear server presence so Telegram alert triggers if IT sends a message
            if (ticketId) {
                fetch(`/tma/api/tickets/${ticketId}/leave`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    }
                }).catch(() => {});
            }

            this.loadTickets(true);
        },

        openAttachmentLink(e, url) {
            if (window.Telegram?.WebApp?.openLink) {
                e.preventDefault();
                window.Telegram.WebApp.openLink(url);
            }
        },

        compressImage(file, maxWidth = 1920, maxHeight = 1920, quality = 0.82) {
            if (!file.type.startsWith('image/') || file.type === 'image/svg+xml' || file.type === 'image/gif') {
                return Promise.resolve(file);
            }
            return new Promise((resolve) => {
                const reader = new FileReader();
                reader.readAsDataURL(file);
                reader.onload = (event) => {
                    const img = new Image();
                    img.src = event.target.result;
                    img.onload = () => {
                        let width = img.width;
                        let height = img.height;

                        if (width > maxWidth || height > maxHeight) {
                            if (width > height) {
                                height = Math.round((height * maxWidth) / width);
                                width = maxWidth;
                            } else {
                                width = Math.round((width * maxHeight) / height);
                                height = maxHeight;
                            }
                        }

                        const canvas = document.createElement('canvas');
                        canvas.width = width;
                        canvas.height = height;
                        const ctx = canvas.getContext('2d');
                        ctx.drawImage(img, 0, 0, width, height);

                        canvas.toBlob((blob) => {
                            if (!blob || blob.size >= file.size) {
                                resolve(file);
                            } else {
                                const compressedFile = new File([blob], file.name, {
                                    type: file.type || 'image/jpeg',
                                    lastModified: Date.now()
                                });
                                resolve(compressedFile);
                            }
                        }, file.type || 'image/jpeg', quality);
                    };
                    img.onerror = () => resolve(file);
                };
                reader.onerror = () => resolve(file);
            });
        },

        async handleReplyFiles(e) {
            const rawFiles = Array.from(e.target.files);
            this.replyError = '';
            for (const file of rawFiles) {
                if (file.size > 26214400) {
                    this.replyError = `File "${file.name}" exceeds the 25MB limit.`;
                    continue;
                }
                if (file.type.startsWith('image/')) {
                    const compressed = await this.compressImage(file);
                    this.replyFiles.push(compressed);
                } else {
                    this.replyFiles.push(file);
                }
            }
            // Refocus text field so user can seamlessly continue typing
            this.$nextTick(() => {
                const input = document.getElementById('chatTextInput');
                if (input) {
                    input.focus();
                }
            });
        },

        removeReplyFile(i) {
            this.replyFiles.splice(i, 1);
            if (this.replyFiles.length === 0) {
                const fi = document.getElementById('chatFileInput');
                if (fi) fi.value = '';
                const pi = document.getElementById('chatPhotoInput');
                if (pi) pi.value = '';
            }
        },

        formatRecTime(sec) {
            const m = Math.floor(sec / 60);
            const s = sec % 60;
            return m + ':' + String(s).padStart(2, '0');
        },

        pickAudioMime() {
            if (typeof MediaRecorder === 'undefined') return '';
            const types = ['audio/mp4', 'audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/ogg'];
            for (const t of types) {
                if (typeof MediaRecorder.isTypeSupported === 'function' && MediaRecorder.isTypeSupported(t)) return t;
            }
            return '';
        },

        async startVoiceRecording() {
            this.replyError = '';
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof MediaRecorder === 'undefined') {
                this.replyError = this.locale === 'km'
                    ? 'កម្មវិធីនេះមិនគាំទ្រការថតសំឡេងទេ (ត្រូវការ HTTPS)។'
                    : 'Voice recording is not supported on this device/browser (HTTPS required).';
                return;
            }
            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                this.recordingStream = stream;
                const mime = this.pickAudioMime();
                const recorder = mime ? new MediaRecorder(stream, { mimeType: mime }) : new MediaRecorder(stream);
                this.audioChunks = [];
                recorder.ondataavailable = (e) => {
                    if (e.data && e.data.size > 0) this.audioChunks.push(e.data);
                };
                recorder.start(250);
                this.mediaRecorder = recorder;
                this.isRecording = true;
                this.recordingSeconds = 0;
                if (window.Telegram?.WebApp?.HapticFeedback) {
                    window.Telegram.WebApp.HapticFeedback.impactOccurred('medium');
                }
                clearInterval(this.recordingTimer);
                this.recordingTimer = setInterval(() => {
                    this.recordingSeconds++;
                    if (this.recordingSeconds >= 180) this.sendVoiceRecording();
                }, 1000);
            } catch (err) {
                this.replyError = this.locale === 'km'
                    ? 'មិនមានសិទ្ធិប្រើមីក្រូហ្វូនទេ។'
                    : 'Microphone permission denied or unavailable.';
            }
        },

        cleanupRecording() {
            clearInterval(this.recordingTimer);
            this.recordingTimer = null;
            if (this.recordingStream) {
                this.recordingStream.getTracks().forEach(t => t.stop());
                this.recordingStream = null;
            }
            this.mediaRecorder = null;
            this.isRecording = false;
            this.recordingSeconds = 0;
        },

        cancelVoiceRecording() {
            try {
                if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
                    this.mediaRecorder.onstop = null;
                    this.mediaRecorder.stop();
                }
            } catch (e) {}
            this.audioChunks = [];
            this.cleanupRecording();
        },

        sendVoiceRecording() {
            if (!this.mediaRecorder || this.mediaRecorder.state === 'inactive') {
                this.cleanupRecording();
                return;
            }
            const targetTicketId = this.selectedTicket ? this.selectedTicket.id : null;
            const rec = this.mediaRecorder;
            const rawMime = rec.mimeType || this.pickAudioMime() || 'audio/webm';
            const baseMime = rawMime.split(';')[0] || 'audio/webm';
            const ext = baseMime.includes('mp4') ? 'm4a' : (baseMime.includes('ogg') ? 'ogg' : 'webm');
            rec.onstop = () => {
                const blob = new Blob(this.audioChunks, { type: baseMime });
                this.audioChunks = [];
                this.cleanupRecording();
                if (blob.size < 200) return;
                if (!targetTicketId || !this.activeTicketModal || !this.selectedTicket || this.selectedTicket.id !== targetTicketId) {
                    return;
                }
                const file = new File([blob], 'voice_' + Date.now() + '.' + ext, { type: baseMime });
                this.replyFiles.push(file);
                if (window.Telegram?.WebApp?.HapticFeedback) {
                    window.Telegram.WebApp.HapticFeedback.notificationOccurred('success');
                }
                this.sendReply();
            };
            rec.stop();
        },

        sendReply() {
            if (!this.selectedTicket || this.sendingReply) return;
            if (!this.replyText && this.replyFiles.length === 0) return;

            this.sendingReply = true;
            this.replyError = '';
            const formData = new FormData();
            if (this.replyText) formData.append('body', this.replyText);
            this.replyFiles.forEach(f => formData.append('attachments[]', f));

            fetch(`/tma/api/tickets/${this.selectedTicket.id}/messages`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: formData
            })
            .then(async res => {
                let data = {};
                try {
                    data = await res.json();
                } catch (err) {
                    if (res.status === 413) {
                        data = { message: 'File is too large for the server. Please attach a smaller file.' };
                    } else {
                        data = { message: `Server error (${res.status}). Please try again.` };
                    }
                }
                this.sendingReply = false;
                if (!res.ok) {
                    if (res.status === 403 && (data.status === 'suspended' || (data.message && data.message.includes('suspended')))) {
                        this.authState = 'suspended';
                        this.suspendedMessage = data.message || 'Your account has been suspended by an administrator.';
                        this.activeTicketModal = false;
                        if (window.Telegram?.WebApp?.showAlert) {
                            window.Telegram.WebApp.showAlert(this.suspendedMessage);
                        }
                        return;
                    }
                    this.replyError = data.message || Object.values(data.errors || {})[0]?.[0] || 'Failed to send message';
                    if (window.Telegram?.WebApp?.showAlert) {
                        window.Telegram.WebApp.showAlert(this.replyError);
                    }
                } else {
                    this.replyText = '';
                    this.replyFiles = [];
                    this.replyError = '';
                    const fi = document.getElementById('chatFileInput');
                    if (fi) fi.value = '';
                    const pi = document.getElementById('chatPhotoInput');
                    if (pi) pi.value = '';
                    const ci = document.getElementById('chatTextInput');
                    if (ci) ci.style.height = '';
                    this.openTicketDetail(this.selectedTicket.id);
                }
            })
            .catch(() => {
                this.sendingReply = false;
                this.replyError = 'Network error while sending reply. Please try again.';
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert(this.replyError);
                }
            });
        },

        submitApprove() {
            if (!this.selectedTicket || !this.selectedTicket.current_approval_step) return;
            this.actioningApproval = true;
            fetch(`/tma/api/approvals/${this.selectedTicket.current_approval_step.id}/approve`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ comments: this.approvalComment })
            })
            .then(res => {
                if (!res.ok) throw new Error('Approve failed');
                return res.json();
            })
            .then(() => {
                this.actioningApproval = false;
                this.showApprovePrompt = false;
                this.approvalComment = '';
                this.loadTickets(true);
                this.openTicketDetail(this.selectedTicket.id);
            })
            .catch(() => {
                this.actioningApproval = false;
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert('Approval submission failed. Please try again.');
                } else {
                    alert('Approval submission failed. Please try again.');
                }
            });
        },

        submitReject() {
            if (!this.selectedTicket || !this.selectedTicket.current_approval_step || !this.rejectionReason) return;
            this.actioningApproval = true;
            fetch(`/tma/api/approvals/${this.selectedTicket.current_approval_step.id}/reject`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ reason: this.rejectionReason })
            })
            .then(res => {
                if (!res.ok) throw new Error('Reject failed');
                return res.json();
            })
            .then(() => {
                this.actioningApproval = false;
                this.showRejectPrompt = false;
                this.rejectionReason = '';
                this.loadTickets(true);
                this.openTicketDetail(this.selectedTicket.id);
            })
            .catch(() => {
                this.actioningApproval = false;
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert('Rejection submission failed. Please try again.');
                } else {
                    alert('Rejection submission failed. Please try again.');
                }
            });
        },

        submitEscalate() {
            if (!this.selectedTicket || !this.selectedTicket.current_approval_step) return;
            this.actioningApproval = true;
            fetch(`/tma/api/approvals/${this.selectedTicket.current_approval_step.id}/escalate`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    comments: this.escalateComment,
                    target_user_id: this.escalateTargetUserId || null
                })
            })
            .then(res => {
                if (!res.ok) throw new Error('Escalate failed');
                return res.json();
            })
            .then(() => {
                this.actioningApproval = false;
                this.showEscalatePrompt = false;
                this.escalateComment = '';
                this.escalateTargetUserId = '';
                this.loadTickets(true);
                this.openTicketDetail(this.selectedTicket.id);
            })
            .catch(() => {
                this.actioningApproval = false;
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert('Escalation failed. Please try again.');
                } else {
                    alert('Escalation failed. Please try again.');
                }
            });
        },

        submitForward() {
            if (!this.selectedTicket || !this.selectedTicket.current_approval_step || !this.forwardTargetUserId) return;
            this.actioningApproval = true;
            fetch(`/tma/api/approvals/${this.selectedTicket.current_approval_step.id}/forward`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    target_user_id: this.forwardTargetUserId,
                    comments: this.forwardComment
                })
            })
            .then(res => {
                if (!res.ok) throw new Error('Forward failed');
                return res.json();
            })
            .then(() => {
                this.actioningApproval = false;
                this.showForwardPrompt = false;
                this.forwardComment = '';
                this.forwardTargetUserId = '';
                this.loadTickets(true);
                this.openTicketDetail(this.selectedTicket.id);
            })
            .catch(() => {
                this.actioningApproval = false;
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert('Delegation failed. Please select an eligible approver.');
                } else {
                    alert('Delegation failed. Please select an eligible approver.');
                }
            });
        },

        confirmResolution() {
            if (!this.selectedTicket) return;
            this.confirmingAction = true;
            fetch(`/tma/api/tickets/${this.selectedTicket.id}/confirm`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                }
            })
            .then(res => {
                if (!res.ok) throw new Error('Confirm failed');
                return res.json();
            })
            .then(() => {
                this.confirmingAction = false;
                this.loadTickets(true);
                this.openTicketDetail(this.selectedTicket.id);
            })
            .catch(() => {
                this.confirmingAction = false;
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert('Resolution confirmation failed. Please try again.');
                } else {
                    alert('Resolution confirmation failed. Please try again.');
                }
            });
        },

        submitReopen() {
            if (!this.selectedTicket || !this.reopenReason) return;
            fetch(`/tma/api/tickets/${this.selectedTicket.id}/reopen`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ reason: this.reopenReason })
            })
            .then(res => {
                if (!res.ok) throw new Error('Reopen failed');
                return res.json();
            })
            .then(() => {
                this.showReopenPrompt = false;
                this.reopenReason = '';
                this.loadTickets(true);
                this.openTicketDetail(this.selectedTicket.id);
            })
            .catch(() => {
                if (window.Telegram?.WebApp?.showAlert) {
                    window.Telegram.WebApp.showAlert('Reopen ticket failed. Please try again.');
                } else {
                    alert('Reopen ticket failed. Please try again.');
                }
            });
        },

        loadFormData() {
            this.loadingFormData = true;
            fetch('/tma/api/form-data?_t=' + Date.now(), {
                headers: {
                    'Accept': 'application/json',
                    'Cache-Control': 'no-cache'
                }
            })
            .then(res => res.json())
            .then(data => {
                this.loadingFormData = false;
                if (data.branches && data.categories) {
                    this.formData = data;
                    try {
                        localStorage.setItem('cbvh_tma_form_data', JSON.stringify(data));
                    } catch (e) {}

                    if (!this.formBranchId && data.branches.length > 0) {
                        this.formBranchId = data.user?.branch_id || data.branches[0].id;
                    }
                    if (data.user?.pending_approvals_count !== undefined) {
                        this.pendingApprovalsCount = data.user.pending_approvals_count;
                    }
                }
            })
            .catch(() => {
                this.loadingFormData = false;
            });
        },

        openNewTicketModal() {
            this.startServiceRequestFlow();
        },

        onParentCategoryChange() {
            const parent = this.formData.categories.find(c => c.id == this.formParentCatId);
            if (parent && parent.children) {
                this.filteredSubcategories = parent.children;
                if (parent.children.length > 0) {
                    this.formSubCatId = parent.children[0].id;
                }
                this.formPriority = parent.default_priority || 'medium';
            } else {
                this.filteredSubcategories = [];
                this.formSubCatId = '';
            }
        },

        async handleNewTicketFiles(e) {
            const rawFiles = Array.from(e.target.files);
            this.formAttachments = [];
            this.formError = '';
            for (const file of rawFiles) {
                if (file.size > 26214400) { // 25MB
                    this.formError = `File "${file.name}" exceeds the 25MB limit. Please choose a smaller file.`;
                    continue;
                }
                if (file.type.startsWith('image/')) {
                    const compressed = await this.compressImage(file);
                    this.formAttachments.push(compressed);
                } else {
                    this.formAttachments.push(file);
                }
            }
        },

        submitNewTicket() {
            if (!this.formSubject || !this.formSubject.trim()) {
                this.formError = 'Please enter a title / subject.';
                return;
            }
            if (!this.formDescription || !this.formDescription.trim()) {
                this.formError = 'Please provide details of your request.';
                return;
            }

            this.submittingTicket = true;
            this.formError = '';

            const formData = new FormData();
            formData.append('ticket_type', this.formTicketType);
            const branchId = this.formBranchId || this.formData.user?.branch_id || (this.formData.branches?.[0]?.id);
            if (branchId) {
                formData.append('branch_id', branchId);
            }
            formData.append('category_id', this.formSubCatId || this.formParentCatId);
            formData.append('priority', this.formPriority || 'medium');
            formData.append('subject', this.formSubject);
            formData.append('description', this.formDescription);
            this.formAttachments.forEach(f => formData.append('attachments[]', f));

            fetch('/tma/api/tickets', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json'
                },
                body: formData
            })
            .then(async res => {
                let data = {};
                try {
                    data = await res.json();
                } catch (err) {
                    if (res.status === 413) {
                        data = { message: 'File is too large for the server. Please attach a smaller file or image.' };
                    } else {
                        data = { message: `Server error (${res.status}). Please try again.` };
                    }
                }
                this.submittingTicket = false;
                if (!res.ok) {
                    this.formError = data.message || Object.values(data.errors || {})[0]?.[0] || 'Failed to submit ticket';
                } else {
                    this.dismissKeyboard();
                    this.formSubject = '';
                    this.formDescription = '';
                    this.formAttachments = [];
                    this.currentView = 'home';
                    this.updateBackButton();
                    this.loadTickets(true);
                    this.currentTab = 'open';
                    this.openTicketDetail(data.ticket_id);
                }
            })
            .catch(() => {
                this.submittingTicket = false;
                this.formError = 'Network error while submitting ticket. Please check your connection and try again.';
            });
        },

        getServiceStepClass(t, step) {
            if (!t) return 'bg-slate-200 text-slate-400';
            const stepApproval = (t.approvals || []).find(a => a.step_number === step);
            if (stepApproval) {
                if (stepApproval.status === 'approved') return 'bg-emerald-500 text-white';
                if (stepApproval.status === 'rejected') return 'bg-rose-100 text-rose-700 border border-rose-300 font-bold';
            }
            if (t.status === 'rejected' || t.status === 'cancelled') {
                return 'bg-slate-100 text-slate-400 border border-slate-200';
            }
            if (!t.is_pending_approval) return 'bg-emerald-500 text-white';
            const currentStepNum = t.current_approval_step?.step_number;
            if (currentStepNum > step) return 'bg-emerald-500 text-white';
            if (currentStepNum === step) return 'bg-blue-600 text-white ring-2 ring-blue-300 animate-pulse';
            return 'bg-slate-200 text-slate-400';
        },

        getServiceStepIcon(t, step) {
            if (!t) return step;
            const stepApproval = (t.approvals || []).find(a => a.step_number === step);
            if (stepApproval) {
                if (stepApproval.status === 'approved') return '✔';
                if (stepApproval.status === 'rejected') return '✕';
            }
            if (t.status === 'rejected' || t.status === 'cancelled') {
                return '—';
            }
            const currentStepNum = t.current_approval_step?.step_number;
            if (!t.is_pending_approval || currentStepNum > step) return '✔';
            return step;
        },

        getFulfillmentStepClass(t) {
            if (!t) return 'bg-slate-200 text-slate-400';
            if (['in_progress', 'pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-500 text-white';
            if (t.status === 'submitted' || t.status === 'assigned') return 'bg-blue-600 text-white ring-2 ring-blue-300 animate-pulse';
            return 'bg-slate-200 text-slate-400';
        },

        getFulfillmentStepIcon(t) {
            if (!t) return '4';
            if (['in_progress', 'pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return '✔';
            return '4';
        },

        isCurrentApprovalStep(approval, t) {
            if (!t || t.status !== 'pending_approval' || !approval) return false;
            if (t.current_approval_step?.id && approval.id) {
                return t.current_approval_step.id === approval.id;
            }
            return t.current_approval_step?.step_number === approval.step_number;
        },

        formatApprovalStepTitle(approval) {
            if (!approval) return '';
            if (this.locale === 'km') {
                if (approval.role_name === 'department_hod' || approval.step_number === 1) return 'ការអនុម័តពីប្រធានផ្នែក (Dept HOD)';
                if (approval.role_name === 'branch_manager') return 'ការអនុម័តពីប្រធានសាខា (Branch Manager)';
                if (approval.role_name === 'it_manager' || approval.step_number === 2) return 'ការអនុម័តពីប្រធាន IT (IT Manager)';
            }
            return approval.step_name || 'Approval Step';
        },

        getTimelineApprovalCircleClass(approval, t) {
            if (!approval) return 'bg-slate-100 text-slate-400 border border-slate-200';
            if (approval.status === 'approved') return 'bg-emerald-500 text-white';
            if (approval.status === 'rejected') return 'bg-rose-500 text-white';
            if (this.isCurrentApprovalStep(approval, t)) return 'bg-blue-600 text-white ring-4 ring-blue-100 animate-pulse';
            return 'bg-slate-100 text-slate-400 border border-slate-200';
        },

        getTimelineApprovalBadgeClass(approval, t) {
            if (!approval) return 'bg-slate-100 text-slate-500 border border-slate-200';
            if (approval.status === 'approved') return 'bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold';
            if (approval.status === 'rejected') return 'bg-rose-50 text-rose-700 border border-rose-200 font-semibold';
            if (this.isCurrentApprovalStep(approval, t)) return 'bg-amber-50 text-amber-700 border border-amber-200 font-semibold';
            return 'bg-slate-100 text-slate-500 border border-slate-200';
        },

        getTimelineApprovalBadgeText(approval, t) {
            if (!approval) return '';
            if (approval.status === 'approved') return this.locale === 'km' ? 'បានអនុម័ត' : 'Approved';
            if (approval.status === 'rejected') return this.locale === 'km' ? 'បានបដិសេធ' : 'Declined';
            if (this.isCurrentApprovalStep(approval, t)) return this.locale === 'km' ? 'រង់ចាំពិនិត្យ' : 'Pending Review';
            if (['rejected', 'cancelled'].includes(t?.status)) return this.locale === 'km' ? 'បានរំលង' : 'Skipped';
            return this.locale === 'km' ? 'ជំហានបន្ទាប់' : 'Queued';
        },

        getTimelineApprovalDetailText(approval, t) {
            if (!approval) return '';
            if (approval.status === 'approved') {
                const who = approval.approver_name || (this.locale === 'km' ? 'ប្រធានផ្នែក' : 'Approver');
                const when = approval.actioned_at_human || approval.actioned_at;
                return (this.locale === 'km' ? `បានអនុម័តដោយ ${who}` : `Approved by ${who}`) + (when ? ` • ${when}` : '');
            }
            if (approval.status === 'rejected') {
                const who = approval.approver_name || (this.locale === 'km' ? 'ប្រធានផ្នែក' : 'Approver');
                const when = approval.actioned_at_human || approval.actioned_at;
                return (this.locale === 'km' ? `បានបដិសេធដោយ ${who}` : `Declined by ${who}`) + (when ? ` • ${when}` : '');
            }
            if (this.isCurrentApprovalStep(approval, t)) {
                if (approval.department_name) {
                    return this.locale === 'km' ? `កំពុងរង់ចាំការពិនិត្យពី ${approval.department_name}` : `Awaiting review & signoff from ${approval.department_name}`;
                }
                return this.locale === 'km' ? 'កំពុងរង់ចាំការពិនិត្យនិងចុះហត្ថលេខា' : 'Awaiting managerial review & signoff';
            }
            if (['rejected', 'cancelled'].includes(t?.status)) {
                return this.locale === 'km' ? 'មិនតម្រូវការបន្ទាប់ពីបដិសេធ' : 'Step cancelled due to request rejection';
            }
            return this.locale === 'km' ? 'រង់ចាំបន្ទាប់ពីជំហានមុនបានអនុម័ត' : 'Queued after prior approval';
        },

        getTimelineFulfillmentCircleClass(t) {
            if (!t) return 'bg-slate-100 text-slate-400 border border-slate-200';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-500 text-white';
            if (['submitted', 'assigned', 'in_progress', 'blocked', 'clarifying'].includes(t.status)) return 'bg-blue-600 text-white ring-4 ring-blue-100 animate-pulse';
            return 'bg-slate-100 text-slate-400 border border-slate-200';
        },

        getTimelineFulfillmentBadgeClass(t) {
            if (!t) return 'bg-slate-100 text-slate-500 border border-slate-200';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold';
            if (['submitted', 'assigned', 'in_progress', 'clarifying'].includes(t.status)) return 'bg-blue-50 text-blue-700 border border-blue-200 font-semibold';
            if (t.status === 'blocked') return 'bg-amber-50 text-amber-700 border border-amber-200 font-semibold';
            return 'bg-slate-100 text-slate-500 border border-slate-200';
        },

        getTimelineFulfillmentBadgeText(t) {
            if (!t) return '';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return this.locale === 'km' ? 'រៀបចំរួច' : 'Fulfilled';
            if (t.status === 'submitted') return this.locale === 'km' ? 'រង់ចាំចាត់តាំង' : 'In Triage';
            if (t.status === 'assigned') return this.locale === 'km' ? 'ចាត់តាំងរួច' : 'Assigned';
            if (t.status === 'in_progress') return this.locale === 'km' ? 'កំពុងរៀបចំ' : 'In Progress';
            if (t.status === 'blocked') return this.locale === 'km' ? 'ផ្អាកជាបណ្តោះអាសន្ន' : 'On Hold';
            if (t.status === 'clarifying') return this.locale === 'km' ? 'ត្រូវការព័ត៌មាន' : 'Clarifying';
            if (['rejected', 'cancelled'].includes(t.status)) return this.locale === 'km' ? 'បានបិទ' : 'Closed';
            return this.locale === 'km' ? 'រង់ចាំការអនុម័ត' : 'Awaiting Approval';
        },

        getTimelineFulfillmentDetailText(t) {
            if (!t) return '';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) {
                return t.technician_name ? (this.locale === 'km' ? `រៀបចំរួចរាល់ដោយ ${t.technician_name}` : `Setup fulfilled by ${t.technician_name}`) : (this.locale === 'km' ? 'រៀបចំរួចរាល់' : 'Setup completed by IT team');
            }
            if (t.status === 'submitted') {
                return this.locale === 'km' ? 'អនុម័តរួចរាល់! ក្រុមការងារ IT កំពុងចាត់តាំងអ្នកបច្ចេកទេស' : 'Approved! IT Help Desk is dispatching a technician';
            }
            if (t.status === 'assigned') {
                return this.locale === 'km' ? `បានចាត់តាំងជូន ${t.technician_name} (រង់ចាំទទួលការងារ)` : `Assigned to ${t.technician_name} (awaiting acceptance)`;
            }
            if (t.status === 'in_progress') {
                return this.locale === 'km' ? `${t.technician_name} កំពុងដំណើរការដំឡើង/រៀបចំជូន` : `${t.technician_name} is actively configuring your request`;
            }
            if (t.status === 'blocked') {
                return t.blocked_reason ? (this.locale === 'km' ? `មូលហេតុផ្អាក៖ ${t.blocked_reason}` : `Hold: ${t.blocked_reason}`) : (this.locale === 'km' ? 'កំពុងរង់ចាំសម្ភារៈ/ឧបករណ៍' : 'Waiting for hardware parts or vendor');
            }
            if (['rejected', 'cancelled'].includes(t.status)) {
                return this.locale === 'km' ? 'មិនដំណើរការដោះស្រាយដោយសារសំណើសុំត្រូវបានបដិសេធ' : 'Workflow terminated due to cancellation or rejection';
            }
            return this.locale === 'km' ? 'នឹងចាប់ផ្តើមភ្លាមៗបន្ទាប់ពីការអនុម័តទាំងស្រុង' : 'IT team will begin setup once all approvals are granted';
        },

        getTimelineResolutionCircleClass(t) {
            if (!t) return 'bg-slate-100 text-slate-400 border border-slate-200';
            if (t.is_closed) return 'bg-emerald-500 text-white';
            if (t.status === 'pending_confirmation') return 'bg-emerald-600 text-white ring-4 ring-emerald-100 animate-pulse';
            if (['rejected', 'cancelled'].includes(t.status)) return 'bg-slate-200 text-slate-500';
            return 'bg-slate-100 text-slate-400 border border-slate-200';
        },

        getTimelineResolutionBadgeClass(t) {
            if (!t) return 'bg-slate-100 text-slate-500 border border-slate-200';
            if (t.is_closed) return 'bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold';
            if (t.status === 'pending_confirmation') return 'bg-emerald-50 text-emerald-800 border border-emerald-300 font-bold';
            if (['rejected', 'cancelled'].includes(t.status)) return 'bg-slate-100 text-slate-600 border border-slate-200';
            return 'bg-slate-100 text-slate-500 border border-slate-200';
        },

        getTimelineResolutionBadgeText(t) {
            if (!t) return '';
            if (t.is_closed) return this.locale === 'km' ? 'បិទបញ្ចប់' : 'Closed';
            if (t.status === 'pending_confirmation') return this.locale === 'km' ? 'រង់ចាំលោកអ្នកបញ្ជាក់' : 'Action Needed';
            if (['rejected', 'cancelled'].includes(t.status)) return this.locale === 'km' ? 'បានបិទ' : 'Closed';
            return this.locale === 'km' ? 'ជំហានចុងក្រោយ' : 'Final Step';
        },

        getTimelineResolutionDetailText(t) {
            if (!t) return '';
            if (t.is_closed) {
                return t.resolved_at ? (this.locale === 'km' ? `បានបិទបញ្ចប់នៅ ${t.resolved_at}` : `Completed & confirmed on ${t.resolved_at}`) : (this.locale === 'km' ? 'បានបញ្ជាក់ការដោះស្រាយជោគជ័យ' : 'Resolution verified & ticket closed');
            }
            if (t.status === 'pending_confirmation') {
                return this.locale === 'km' ? 'ការងារបានរួចរាល់ហើយ សូមពិនិត្យផ្ទៀងផ្ទាត់និងចុចបញ្ជាក់ខាងលើ' : 'Service completed. Please inspect and confirm resolution above.';
            }
            if (['rejected', 'cancelled'].includes(t.status)) {
                return t.cancellation_reason || (this.locale === 'km' ? 'សំណើសុំត្រូវបានបិទបញ្ចប់' : 'Request was closed or rejected');
            }
            return this.locale === 'km' ? 'ការបញ្ជាក់ផ្ទៀងផ្ទាត់ពីអ្នកស្នើសុំបន្ទាប់ពីរៀបចំរួចរាល់' : 'Requester verification after service completion';
        },

        getIncidentTriageCircleClass(t) {
            if (!t) return 'bg-slate-100 text-slate-400 border border-slate-200';
            if (t.status === 'submitted') return 'bg-blue-600 text-white ring-4 ring-blue-100 animate-pulse';
            if (['assigned', 'in_progress', 'blocked', 'clarifying', 'pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-500 text-white';
            return 'bg-slate-100 text-slate-400 border border-slate-200';
        },

        getIncidentTriageBadgeClass(t) {
            if (!t) return 'bg-slate-100 text-slate-500 border border-slate-200';
            if (t.status === 'submitted') return 'bg-blue-50 text-blue-700 border border-blue-200 font-semibold';
            if (['assigned', 'in_progress', 'blocked', 'clarifying', 'pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold';
            return 'bg-slate-100 text-slate-500 border border-slate-200';
        },

        getIncidentTriageBadgeText(t) {
            if (!t) return '';
            if (t.status === 'submitted') return this.locale === 'km' ? 'កំពុងពិនិត្យ' : 'In Triage';
            if (['assigned', 'in_progress', 'blocked', 'clarifying', 'pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return this.locale === 'km' ? 'ចាត់តាំងរួច' : 'Assigned';
            if (['rejected', 'cancelled'].includes(t.status)) return this.locale === 'km' ? 'បានបោះបង់' : 'Cancelled';
            return this.locale === 'km' ? 'ជំហានបន្ទាប់' : 'Queued';
        },

        getIncidentTriageDetailText(t) {
            if (!t) return '';
            if (t.status === 'submitted') {
                return this.locale === 'km' ? 'ក្រុមការងារ IT Help Desk កំពុងពិនិត្យដើម្បីចាត់តាំងអ្នកបច្ចេកទេស' : 'IT Help Desk is reviewing ticket details and assigning a technician';
            }
            if (t.technician_name) {
                return this.locale === 'km' ? `បានចាត់តាំងជូនលោក/អ្នក ${t.technician_name}` : `Assigned to ${t.technician_name}`;
            }
            return this.locale === 'km' ? 'បានចាត់តាំងជូនអ្នកបច្ចេកទេស' : 'Assigned to IT technician';
        },

        getIncidentTroubleshootingCircleClass(t) {
            if (!t) return 'bg-slate-100 text-slate-400 border border-slate-200';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-500 text-white';
            if (['assigned', 'in_progress'].includes(t.status)) return 'bg-blue-600 text-white ring-4 ring-blue-100 animate-pulse';
            if (t.status === 'blocked' || t.status === 'clarifying') return 'bg-amber-500 text-white ring-4 ring-amber-100 animate-pulse';
            return 'bg-slate-100 text-slate-400 border border-slate-200';
        },

        getIncidentTroubleshootingBadgeClass(t) {
            if (!t) return 'bg-slate-100 text-slate-500 border border-slate-200';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return 'bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold';
            if (['assigned', 'in_progress'].includes(t.status)) return 'bg-blue-50 text-blue-700 border border-blue-200 font-semibold';
            if (t.status === 'blocked' || t.status === 'clarifying') return 'bg-amber-50 text-amber-700 border border-amber-200 font-semibold';
            return 'bg-slate-100 text-slate-500 border border-slate-200';
        },

        getIncidentTroubleshootingBadgeText(t) {
            if (!t) return '';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) return this.locale === 'km' ? 'ដោះស្រាយរួច' : 'Fix Applied';
            if (t.status === 'assigned') return this.locale === 'km' ? 'រង់ចាំទទួល' : 'Awaiting Tech';
            if (t.status === 'in_progress') return this.locale === 'km' ? 'កំពុងដោះស្រាយ' : 'Troubleshooting';
            if (t.status === 'blocked') return this.locale === 'km' ? 'ផ្អាកជាបណ្តោះអាសន្ន' : 'On Hold';
            if (t.status === 'clarifying') return this.locale === 'km' ? 'ត្រូវការព័ត៌មាន' : 'Clarifying';
            if (['rejected', 'cancelled'].includes(t.status)) return this.locale === 'km' ? 'បានបោះបង់' : 'Cancelled';
            return this.locale === 'km' ? 'ជំហានបន្ទាប់' : 'Queued';
        },

        getIncidentTroubleshootingDetailText(t) {
            if (!t) return '';
            if (['pending_confirmation', 'resolved_confirmed', 'resolved_auto_closed'].includes(t.status)) {
                return this.locale === 'km' ? 'អ្នកបច្ចេកទេសបានដោះស្រាយនិងធ្វើតេស្តរួចរាល់' : 'Technician completed and tested the fix successfully';
            }
            if (t.status === 'assigned') {
                return t.technician_name ? (this.locale === 'km' ? `${t.technician_name} ទទួលការងារនិងត្រៀមចុះដោះស្រាយ` : `${t.technician_name} received ticket and will troubleshoot shortly`) : (this.locale === 'km' ? 'អ្នកបច្ចេកទេសត្រៀមចុះដោះស្រាយ' : 'Technician will begin troubleshooting shortly');
            }
            if (t.status === 'in_progress') {
                return t.technician_name ? (this.locale === 'km' ? `${t.technician_name} កំពុងពិនិត្យនិងដោះស្រាយបញ្ហាផ្ទាល់` : `${t.technician_name} is actively troubleshooting the problem`) : (this.locale === 'km' ? 'កំពុងធ្វើការដោះស្រាយ' : 'Actively troubleshooting the problem');
            }
            if (t.status === 'blocked') {
                return t.blocked_reason ? (this.locale === 'km' ? `មូលហេតុផ្អាក៖ ${t.blocked_reason}` : `Hold: ${t.blocked_reason}`) : (this.locale === 'km' ? 'កំពុងរង់ចាំគ្រឿងបន្លាស់ ឬអ្នកផ្គត់ផ្គង់ខាងក្រៅ' : 'Waiting for hardware parts or vendor assistance');
            }
            if (t.status === 'clarifying') {
                return this.locale === 'km' ? 'IT ត្រូវការព័ត៌មានបន្ថែម សូមឆ្លើយតបសារក្នុងប្រអប់ជជែកខាងក្រោម' : 'IT Help Desk has sent questions. Please reply in the chat below.';
            }
            return this.locale === 'km' ? 'អ្នកបច្ចេកទេសនឹងចាប់ផ្តើមបន្ទាប់ពីការចាត់តាំង' : 'Technician will begin troubleshooting once assigned';
        },

        getStatusBannerClass(status) {
            const map = {
                'pending_approval': 'bg-amber-50 text-amber-900 border border-amber-200',
                'submitted': 'bg-blue-50 text-blue-900 border border-blue-200',
                'assigned': 'bg-purple-50 text-purple-900 border border-purple-200',
                'in_progress': 'bg-indigo-50 text-indigo-900 border border-indigo-200',
                'blocked': 'bg-red-50 text-red-900 border border-red-200',
                'pending_confirmation': 'bg-emerald-50 text-emerald-900 border border-emerald-300 font-bold',
                'resolved_confirmed': 'bg-slate-100 text-slate-800 border border-slate-200',
                'resolved_auto_closed': 'bg-slate-100 text-slate-800 border border-slate-200',
                'rejected': 'bg-rose-50 text-rose-900 border border-rose-200',
                'reopened': 'bg-rose-50 text-rose-900 border border-rose-200',
                'cancelled': 'bg-slate-100 text-slate-600 border border-slate-200'
            };
            return map[status] || 'bg-slate-50 text-slate-700 border border-slate-200';
        },

        getCurrentStageTitle(t) {
            if (!t) return '';
            if (t.status === 'pending_approval') return (t.current_approval_step?.step_name || 'Approval Required');
            if (t.status === 'submitted') return 'Approved & Received by IT';
            if (t.status === 'assigned') return 'Assigned to IT Technician';
            if (t.status === 'in_progress') return 'Work In Progress / Setup';
            if (t.status === 'blocked') return 'Procurement / Parts Hold';
            if (t.status === 'pending_confirmation') return 'Fulfillment Ready - Confirm Signoff';
            if (t.status === 'resolved_confirmed' || t.status === 'resolved_auto_closed') return 'Completed & Closed';
            if (t.status === 'rejected') {
                const rejStep = (t.approvals || []).find(a => a.status === 'rejected');
                if (rejStep) return 'Rejected at ' + rejStep.step_name;
                return 'Request Rejected';
            }
            return t.status;
        },

        getCurrentStageDetail(t) {
            if (!t) return '';
            if (t.status === 'pending_approval') {
                return 'Waiting for ' + (t.current_approval_step?.step_name || 'HOD') + ' review & signoff.';
            }
            if (t.status === 'submitted') return 'All approvals granted! Waiting for Help Desk triage & technician dispatch.';
            if (t.status === 'assigned') return 'Assigned to ' + t.technician_name + '. Awaiting technician acceptance.';
            if (t.status === 'in_progress') return t.technician_name + ' is actively configuring/procuring your request.';
            if (t.status === 'blocked') return 'Hold Reason: ' + (t.blocked_reason || 'Waiting for supplier/parts.');
            if (t.status === 'pending_confirmation') return 'IT completed the request. Please verify and confirm resolution above.';
            if (t.status === 'rejected') {
                const rejStep = (t.approvals || []).find(a => a.status === 'rejected');
                if (rejStep) {
                    const approver = rejStep.approver_name || rejStep.step_name;
                    const reason = rejStep.comments || t.cancellation_reason || 'Declined during review.';
                    return `Declined by ${approver}. Reason: ${reason}`;
                }
                return 'Reason: ' + (t.cancellation_reason || 'Declined during review.');
            }
            return 'Processing normal workflow.';
        },

        getCurrentStageEmoji(t) {
            if (!t) return '📋';
            if (t.status === 'pending_approval') return '⏳';
            if (t.status === 'submitted') return '📥';
            if (t.status === 'assigned') return '👤';
            if (t.status === 'in_progress') return '🛠';
            if (t.status === 'blocked') return '🛑';
            if (t.status === 'pending_confirmation') return '✨';
            if (t.status === 'resolved_confirmed') return '✔';
            if (t.status === 'rejected') return '❌';
            return '📋';
        },

        getIncidentStageTitle(t) {
            if (!t) return '';
            if (t.status === 'submitted') return 'Reported - In Triage';
            if (t.status === 'assigned') return 'Assigned to Technician';
            if (t.status === 'in_progress') return 'Technician Working';
            if (t.status === 'blocked') return 'Blocked / Waiting on Parts';
            if (t.status === 'clarifying') return 'IT Help Desk Needs Information';
            if (t.status === 'pending_confirmation') return 'Fix Completed - Verify Resolution';
            if (t.status === 'resolved_confirmed') return 'Resolved & Confirmed';
            if (t.status === 'reopened') return 'Reopened - Returned to Tech';
            return t.status;
        },

        getIncidentStageDetail(t) {
            if (!t) return '';
            if (t.status === 'submitted') return 'Waiting for IT Help Desk specialist to review & dispatch technician.';
            if (t.status === 'assigned') return 'Assigned to ' + t.technician_name + '. Tech will accept shortly.';
            if (t.status === 'in_progress') return t.technician_name + ' is actively troubleshooting the problem.';
            if (t.status === 'blocked') return 'Blocked: ' + (t.blocked_reason || 'Waiting on vendor or replacement.');
            if (t.status === 'clarifying') return 'Please read IT message below and submit your reply.';
            if (t.status === 'pending_confirmation') return 'Technician tested the fix. Please test and confirm above.';
            return 'Issue is being handled.';
        },

        getIncidentStageEmoji(t) {
            if (!t) return '⚡';
            if (t.status === 'submitted') return '📥';
            if (t.status === 'assigned') return '👤';
            if (t.status === 'in_progress') return '🛠';
            if (t.status === 'blocked') return '🛑';
            if (t.status === 'pending_confirmation') return '✨';
            if (t.status === 'resolved_confirmed') return '✔';
            return '⚡';
        },

        getStatusBadgeClass(status) {
            const map = {
                'pending_approval': 'bg-blue-50 text-blue-800 border border-blue-300 font-bold',
                'submitted': 'bg-blue-100 text-blue-800 font-semibold',
                'clarifying': 'bg-amber-100 text-amber-900 border border-amber-300',
                'assigned': 'bg-blue-50 text-blue-700 border border-blue-200',
                'in_progress': 'bg-amber-100 text-amber-900 border border-amber-300 font-bold',
                'blocked': 'bg-amber-100 text-amber-800 border border-amber-300',
                'pending_confirmation': 'bg-amber-100 text-amber-900 border border-amber-400 font-bold',
                'resolved_confirmed': 'bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold',
                'resolved_auto_closed': 'bg-emerald-50 text-emerald-700 border border-emerald-100',
                'reopened': 'bg-blue-100 text-blue-800 border border-blue-300 font-bold',
                'rejected': 'bg-rose-100 text-rose-800 border border-rose-300',
                'cancelled': 'bg-slate-100 text-slate-400'
            };
            return map[status] || 'bg-slate-100 text-slate-700';
        },

        scrollToBottom(force = false, smooth = false) {
            // If user is scrolled up reading chat history and this wasn't an explicit force, never interrupt them
            if (!force && !this.isNearBottom) {
                return;
            }
            const doScroll = () => {
                const c = document.getElementById('timelineContainer');
                if (c) {
                    if (smooth) {
                        c.scrollTo({ top: c.scrollHeight + 10000, behavior: 'smooth' });
                    } else {
                        c.scrollTop = c.scrollHeight + 10000;
                    }
                    this.isNearBottom = true;
                    this.showScrollBottomBtn = false;
                    this.hasNewIncomingMessage = false;
                }
            };
            this.$nextTick(doScroll);
            if (force) {
                setTimeout(doScroll, 40);
                setTimeout(doScroll, 120);
                setTimeout(doScroll, 300);
            }
        },

        onTimelineScroll(e) {
            const c = e.target;
            const dist = c.scrollHeight - c.scrollTop - c.clientHeight;
            this.isNearBottom = dist < 120;
            this.showScrollBottomBtn = dist > 240;
            if (this.isNearBottom) {
                this.hasNewIncomingMessage = false;
            }
        },

        isNewDay(idx) {
            if (idx === 0) return true;
            const prev = this.messages[idx - 1];
            const curr = this.messages[idx];
            if (!prev || !curr || !prev.created_at || !curr.created_at) return false;
            return prev.created_at.split(' ')[0] !== curr.created_at.split(' ')[0];
        },

        shouldShowTimeSeparator(idx) {
            if (idx === 0) return false;
            const prev = this.messages[idx - 1];
            const curr = this.messages[idx];
            if (!prev || !curr || !prev.created_at || !curr.created_at) return false;
            if (this.isNewDay(idx)) return false; // Date separator already displays
            try {
                const parse = (str) => {
                    const [d, t] = str.split(' ');
                    if (!d || !t) return 0;
                    const [day, mon, yr] = d.split('-');
                    const months = {Jan:0,Feb:1,Mar:2,Apr:3,May:4,Jun:5,Jul:6,Aug:7,Sep:8,Oct:9,Nov:10,Dec:11};
                    const [hr, min] = t.split(':');
                    return new Date(yr, months[mon] ?? 0, day, hr, min).getTime();
                };
                const diff = parse(curr.created_at) - parse(prev.created_at);
                return diff > 20 * 60 * 1000;
            } catch (e) {
                return false;
            }
        },

        getDayLabel(msg) {
            if (!msg || !msg.created_at) return '';
            const datePart = msg.created_at.split(' ')[0]; // '26-Oct-2026'
            const today = new Date();
            const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            const pad = (n) => String(n).padStart(2, '0');
            const todayStr = `${pad(today.getDate())}-${months[today.getMonth()]}-${today.getFullYear()}`;
            
            const yesterday = new Date();
            yesterday.setDate(today.getDate() - 1);
            const yesterdayStr = `${pad(yesterday.getDate())}-${months[yesterday.getMonth()]}-${yesterday.getFullYear()}`;

            if (datePart === todayStr) return 'Today';
            if (datePart === yesterdayStr) return 'Yesterday';
            return datePart.replace(/-/g, ' ');
        },

        isSameMsgGroup(a, b) {
            if (!a || !b) return false;
            if (a.visibility === 'system_event' || b.visibility === 'system_event') return false;
            return Boolean(a.is_me) === Boolean(b.is_me)
                && (a.sender_name || '') === (b.sender_name || '')
                && (a.created_at || '') === (b.created_at || '');
        },

        isFirstInGroup(idx) {
            if (idx <= 0) return true;
            return !this.isSameMsgGroup(this.messages[idx - 1], this.messages[idx]);
        },

        isLastInGroup(idx) {
            if (!this.messages || idx >= this.messages.length - 1) return true;
            return !this.isSameMsgGroup(this.messages[idx], this.messages[idx + 1]);
        },

        formatBubbleTime(msg) {
            if (!msg || !msg.created_at) return '';
            const parts = msg.created_at.split(' ');
            if (parts.length > 1) {
                const timePart = parts[1]; // e.g. "13:05" or "04:39"
                const [hStr, mStr] = timePart.split(':');
                if (hStr !== undefined && mStr !== undefined) {
                    let h = parseInt(hStr, 10);
                    const ampm = h >= 12 ? 'PM' : 'AM';
                    h = h % 12;
                    h = h ? h : 12;
                    return `${h}:${mStr} ${ampm}`;
                }
                return timePart;
            }
            return msg.created_at;
        },

        formatFileSize(bytes) {
            if (!bytes || bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return (bytes / Math.pow(k, i)).toFixed(1) + ' ' + sizes[i];
        },

        openLightbox(url, filename, downloadUrl) {
            this.lightboxUrl = url;
            this.lightboxFilename = filename || 'Image Preview';
            this.lightboxDownloadUrl = downloadUrl || url;
            this.showLightbox = true;
        },

        getFileExtension(filename) {
            if (!filename) return 'FILE';
            const parts = filename.split('.');
            const ext = parts.length > 1 ? parts.pop() : '';
            return ext ? ext.slice(0, 4).toUpperCase() : 'FILE';
        },

        getFileBadgeClass(filename, isMe) {
            const ext = (filename || '').split('.').pop().toLowerCase();
            if (['pdf'].includes(ext)) return 'bg-rose-500 text-white';
            if (['doc', 'docx'].includes(ext)) return 'bg-blue-600 text-white';
            if (['xls', 'xlsx', 'csv'].includes(ext)) return 'bg-emerald-600 text-white';
            if (['zip', 'rar', '7z', 'tar', 'gz'].includes(ext)) return 'bg-amber-600 text-white';
            return isMe ? 'bg-blue-800 text-white' : 'bg-slate-700 text-white';
        },

        touchStartY: 0,

        isMobileDevice() {
            try {
                const tgPlatform = window.Telegram?.WebApp?.platform;
                if (tgPlatform) {
                    return ['ios', 'android', 'android_x'].includes(tgPlatform);
                }
                return ('ontouchstart' in window) || (navigator.maxTouchPoints > 0) || window.matchMedia('(hover: none) and (pointer: coarse)').matches;
            } catch (e) {
                return false;
            }
        },

        handleTimelineTouchStart(e) {
            if (e.touches && e.touches.length > 0) {
                this.touchStartY = e.touches[0].clientY;
            }
        },

        handleTimelineTouchMove(e) {
            // Only on mobile touch devices when an input is actively focused
            if (!this.isMobileDevice()) return;
            if (document.activeElement && ['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
                if (e.touches && e.touches.length > 0) {
                    const deltaY = e.touches[0].clientY - this.touchStartY;
                    // User actively dragging downwards on messages -> dismiss keyboard
                    if (deltaY > 35) {
                        this.dismissKeyboard();
                    }
                }
            }
        },

        handleTimelineClick(e) {
            if (!this.isMobileDevice()) return;
            if (document.activeElement && ['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
                if (!e.target.closest('input, textarea, button, a, select, label, img')) {
                    this.dismissKeyboard();
                }
            }
        },

        autoResizeChatInput(el) {
            if (!el) return;
            el.style.height = 'auto';
            el.style.height = Math.max(38, Math.min(el.scrollHeight, 112)) + 'px';
        },

        handleChatEnter(e) {
            // On desktop/PC, Enter sends the message; Shift+Enter creates a new line
            if (!this.isMobileDevice() && !e.shiftKey) {
                e.preventDefault();
                this.sendReply();
                return;
            }
            // On mobile or Shift+Enter, allow newline and dynamically auto-expand
            this.$nextTick(() => {
                this.autoResizeChatInput(e.target);
            });
        },

        dismissKeyboard() {
            this.isReplyFocused = false;
            if (document.activeElement && typeof document.activeElement.blur === 'function') {
                document.activeElement.blur();
            }
        },

        updateBackButton() {
            const tg = window.Telegram?.WebApp;
            if (!tg?.BackButton) return;
            try {
                if (this.showLogoutModal || this.showLightbox || this.showTicketInfo || this.activeTicketModal || this.currentView !== 'home') {
                    tg.BackButton.show();
                } else {
                    tg.BackButton.hide();
                }
            } catch (e) {}
        },

        handleBackButtonClick() {
            // 0. If logout confirmation modal is open, dismiss it
            if (this.showLogoutModal) {
                this.showLogoutModal = false;
                this.updateBackButton();
                return;
            }
            // 1. If an input or textarea is currently focused, hide keyboard first
            if (document.activeElement && ['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
                this.dismissKeyboard();
                return;
            }
            // 2. If lightbox is open, close lightbox
            if (this.showLightbox) {
                this.showLightbox = false;
                this.updateBackButton();
                return;
            }
            // 3. If ticket info / details page is open, return back to chat
            if (this.showTicketInfo) {
                this.showTicketInfo = false;
                this.updateBackButton();
                return;
            }
            // 4. If approval/rejection/escalate/forward/reopen prompt is open, close prompt
            if (this.showApprovePrompt || this.showRejectPrompt || this.showEscalatePrompt || this.showForwardPrompt || this.showReopenPrompt) {
                this.showApprovePrompt = false;
                this.showRejectPrompt = false;
                this.showEscalatePrompt = false;
                this.showForwardPrompt = false;
                this.showReopenPrompt = false;
                return;
            }
            // 5. If ticket detail chat modal is open, close it
            if (this.activeTicketModal) {
                this.closeTicketModal();
                this.updateBackButton();
                return;
            }
            // 6. Multi-View navigation stack transitions
            if (this.currentView === 'new_ticket_form') {
                this.currentView = 'category_select';
                this.updateBackButton();
                return;
            }
            if (this.currentView === 'category_select' || this.currentView === 'tickets_list') {
                this.currentView = 'home';
                this.updateBackButton();
                return;
            }
        },

        copyTicketCode(code) {
            if (!code) return;
            try {
                navigator.clipboard.writeText(code);
                if (window.Telegram?.WebApp?.showPopup) {
                    window.Telegram.WebApp.showPopup({
                        title: 'Copied',
                        message: `Ticket code ${code} copied to clipboard!`,
                        buttons: [{ type: 'ok' }]
                    });
                }
            } catch (e) {}
        }
    }
}
</script>
