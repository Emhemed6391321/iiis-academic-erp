<div x-show="currentSection === 'procedures'" 
     class="space-y-6"
     x-data="sopDirectory()">

                <!-- Header Banner -->
                <div class="p-6 md:p-8 rounded-[24px] border relative overflow-hidden transition-all duration-300"
                     :class="darkMode ? 'bg-gradient-to-br from-slate-900 via-blue-950/20 to-slate-900 border-slate-800 shadow-[0_16px_36px_rgba(0,0,0,0.3)]' : 'bg-gradient-to-br from-white via-blue-50/20 to-blue-50/30 border-[#e8ebf2] shadow-[0_16px_36px_rgba(15,23,42,0.05)]'">
                    
                    <div class="relative z-10 flex flex-col lg:flex-row items-start lg:items-center justify-between gap-6 pb-6 border-b"
                         :class="darkMode ? 'border-slate-800' : 'border-slate-100'">
                        <div class="flex items-center space-x-4 space-x-reverse">
                            <div class="w-14 h-14 rounded-2xl bg-gradient-to-tr from-primary to-primary-dark flex items-center justify-center text-white shadow-lg shadow-primary-dark/30 flex-shrink-0">
                                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/>
                                </svg>
                            </div>
                            <div>
                                <div class="flex flex-wrap items-center gap-3">
                                    <h2 class="text-xl sm:text-2xl font-black text-slate-900 dark:text-white tracking-tight">
                                        دليل الإجراءات التشغيلية الموحد (SOP Directory)
                                    </h2>
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold font-mono bg-primary/20 text-primary-dark dark:text-blue-300 border border-primary/30">
                                        v2.5 Interactive Edition
                                    </span>
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-amber-500/20 text-amber-500 border border-amber-500/30 flex items-center gap-1">
                                        <span>🚀</span>
                                        <span>يدعم الرحلة الافتراضية والتلميحات الذكية</span>
                                    </span>
                                </div>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5 leading-relaxed">
                                    المرجع الإداري والتشغيلي الموحد لكافة خدمات «مَنْهَل» — استكشف خطوات كل إجراء بصرياً أو انطلق في جولة تفاعلية خطوة بخطوة مع التلميحات الذكية وضوابط الأمان.
                                </p>
                            </div>
                        </div>

                        <!-- Statistics Counters -->
                        <div class="flex items-center gap-3 w-full lg:w-auto overflow-x-auto pb-2 lg:pb-0">
                            <div class="px-4 py-2.5 rounded-2xl border flex items-center gap-3"
                                 :class="darkMode ? 'bg-slate-800/80 border-slate-700 text-slate-200' : 'bg-white border-[#e8ebf2] text-slate-800 shadow-sm'">
                                <div class="w-8 h-8 rounded-xl bg-primary/20 text-primary dark:text-blue-400 flex items-center justify-center font-black text-sm">
                                    9
                                </div>
                                <div class="text-right">
                                    <div class="text-[0.625rem] text-slate-400 font-bold">أنظمة مركزية</div>
                                    <div class="text-xs font-black">حوكمة متكاملة</div>
                                </div>
                            </div>

                            <div class="px-4 py-2.5 rounded-2xl border flex items-center gap-3"
                                 :class="darkMode ? 'bg-slate-800/80 border-slate-700 text-slate-200' : 'bg-white border-[#e8ebf2] text-slate-800 shadow-sm'">
                                <div class="w-8 h-8 rounded-xl bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 flex items-center justify-center font-black text-sm"
                                     x-text="procedures.length">
                                </div>
                                <div class="text-right">
                                    <div class="text-[0.625rem] text-slate-400 font-bold">إجراءات موثقة</div>
                                    <div class="text-xs font-black">مع محاكاة تفاعلية</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Search and Filter Controls -->
                    <div class="pt-6 space-y-4">
                        <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                            <!-- Search Bar -->
                            <div class="relative w-full md:w-96">
                                <span class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none text-slate-400">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                                </span>
                                <input type="text" 
                                       x-model="sopSearch"
                                       placeholder="ابحث برمز الإجراء، العنوان، المسؤول، أو النظام..."
                                       class="w-full pr-10 pl-4 py-2.5 rounded-xl border text-xs font-medium transition-all outline-none"
                                       :class="darkMode ? 'bg-slate-800/90 border-slate-700 text-slate-200 placeholder-slate-500 focus:border-primary' : 'bg-white border-slate-200 text-slate-800 placeholder-slate-400 focus:border-primary shadow-sm'">
                                <button x-show="sopSearch" 
                                        @click="sopSearch = ''" 
                                        class="absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400 hover:text-slate-600">
                                    ✕
                                </button>
                            </div>

                            <!-- Expand / Results Count -->
                            <div class="flex items-center gap-2 self-end md:self-auto text-xs">
                                <span class="text-slate-400">عدد الإجراءات المعروضة:</span>
                                <span class="font-bold text-primary dark:text-blue-400 font-mono" x-text="filteredProcedures.length"></span>
                            </div>
                        </div>

                        <!-- System Selection Filter Tabs -->
                        <div class="flex items-center gap-2 overflow-x-auto pb-2 scrollbar-thin">
                            <template x-for="sys in systems" :key="sys.id">
                                <button @click="activeSopSystem = sys.id"
                                        class="px-3.5 py-2 rounded-xl text-xs font-bold transition-all whitespace-nowrap flex items-center gap-2 border flex-shrink-0"
                                        :class="activeSopSystem === sys.id 
                                            ? 'bg-gradient-to-r from-primary to-primary-dark text-white border-primary shadow-md shadow-primary-dark/20' 
                                            : (darkMode ? 'bg-slate-800/80 border-slate-700 text-slate-300 hover:bg-slate-700' : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50')">
                                    <span x-text="sys.icon"></span>
                                    <span x-text="sys.name"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Procedures Cards Accordion Grid -->
                <div class="space-y-4">
                    <template x-for="proc in filteredProcedures" :key="proc.code">
                        <div class="rounded-2xl border transition-all duration-200 overflow-hidden"
                             :class="expandedSop === proc.code 
                                 ? (darkMode ? 'bg-slate-900 border-primary/50 shadow-xl shadow-blue-950/20' : 'bg-white border-primary/60 shadow-lg shadow-primary-dark/5')
                                 : (darkMode ? 'bg-slate-900/80 border-slate-800 hover:border-slate-700' : 'bg-white border-[#e8ebf2] hover:border-slate-300 shadow-sm')">
                            
                            <!-- Card Header (Click to toggle accordion) -->
                            <div class="p-5 flex flex-col md:flex-row md:items-center justify-between gap-4 cursor-pointer select-none"
                                 @click="expandedSop = (expandedSop === proc.code ? '' : proc.code)">
                                
                                <div class="flex items-start gap-4">
                                    <!-- SOP Code Badge -->
                                    <div class="w-12 h-12 rounded-xl flex flex-col items-center justify-center font-mono font-black text-xs flex-shrink-0 shadow-sm"
                                         :class="darkMode ? 'bg-blue-950/60 text-blue-400 border border-primary-dark/50' : 'bg-blue-50 text-primary-dark border border-blue-200'">
                                        <span class="text-[0.5625rem] text-slate-400">كود</span>
                                        <span x-text="proc.code.replace('SOP-', '')"></span>
                                    </div>

                                    <div>
                                        <div class="flex flex-wrap items-center gap-2 mb-1.5">
                                            <span class="text-[0.6875rem] font-bold text-slate-400" x-text="proc.systemName"></span>
                                            <span class="text-slate-300 dark:text-slate-700">•</span>
                                            <span class="px-2 py-0.5 rounded-full text-[0.625rem] font-black"
                                                  :class="proc.badgeColor === 'emerald' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20' :
                                                          proc.badgeColor === 'rose' ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400 border border-rose-500/20' :
                                                          proc.badgeColor === 'amber' ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/20' :
                                                          proc.badgeColor === 'purple' ? 'bg-purple-500/15 text-purple-600 dark:text-purple-400 border border-purple-500/20' :
                                                          proc.badgeColor === 'sky' ? 'bg-sky-500/15 text-sky-600 dark:text-sky-400 border border-sky-500/20' :
                                                          'bg-teal-500/15 text-teal-600 dark:text-teal-400 border border-teal-500/20'"
                                                  x-text="proc.badge">
                                            </span>
                                            <!-- Interactive Tour Badge -->
                                            <span class="px-2 py-0.5 rounded-full text-[0.625rem] font-bold bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/25 flex items-center gap-1">
                                                <span>🚀</span>
                                                <span>رحلة تفاعلية</span>
                                            </span>
                                        </div>

                                        <h3 class="text-sm sm:text-base font-black text-slate-900 dark:text-white"
                                            x-text="proc.title">
                                        </h3>

                                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 line-clamp-1"
                                           x-text="proc.objective">
                                        </p>
                                    </div>
                                </div>

                                <div class="flex items-center gap-3 self-end md:self-auto flex-shrink-0">
                                    <div class="text-right hidden sm:block">
                                        <div class="text-[0.625rem] text-slate-400 font-bold">المسؤولية الإدارية:</div>
                                        <div class="text-xs font-bold text-slate-700 dark:text-slate-300" x-text="proc.role"></div>
                                    </div>

                                    <div class="w-8 h-8 rounded-full flex items-center justify-center transition-transform duration-200"
                                         :class="expandedSop === proc.code ? 'rotate-180 bg-primary text-white' : (darkMode ? 'bg-slate-800 text-slate-400' : 'bg-slate-100 text-slate-600')">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                    </div>
                                </div>
                            </div>

                            <!-- Expanded SOP Details -->
                            <div x-show="expandedSop === proc.code" 
                                 x-collapse
                                 class="p-6 border-t space-y-6"
                                 :class="darkMode ? 'border-slate-800 bg-slate-900/40' : 'border-slate-100 bg-slate-50/40'">

                                <!-- Goal & Navigation Actions Bar -->
                                <div class="p-4 rounded-xl border flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4"
                                     :class="darkMode ? 'bg-slate-800/60 border-slate-700' : 'bg-white border-slate-200 shadow-sm'">
                                    <div class="space-y-1">
                                        <div class="text-[0.6875rem] font-black text-primary dark:text-blue-400 flex items-center gap-1.5">
                                            <span>🎯 الهدف من الإجراء:</span>
                                        </div>
                                        <p class="text-xs font-medium text-slate-700 dark:text-slate-300" x-text="proc.objective"></p>
                                    </div>

                                    <div class="flex items-center gap-2.5 flex-wrap self-end sm:self-auto flex-shrink-0">
                                        <!-- Interactive Tour Launch Button -->
                                        <button @click.stop="startTour(proc)"
                                                class="px-3.5 py-2 rounded-xl text-xs font-bold bg-gradient-to-r from-amber-500 to-orange-500 text-white shadow-md shadow-blue-900/20 hover:scale-105 transition-all flex items-center gap-2 whitespace-nowrap">
                                            <span>🚀</span>
                                            <span>بدء الرحلة الافتراضية (Walkthrough)</span>
                                        </button>

                                        <!-- Quick Launch Execution Button -->
                                        <button @click.stop="currentSection = proc.targetSection; if(proc.targetAction) runAction(proc.targetAction);"
                                                class="px-3.5 py-2 rounded-xl text-xs font-bold bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-primary-dark/20 hover:scale-105 transition-all flex items-center gap-2 whitespace-nowrap">
                                            <span x-text="proc.targetLabel"></span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Visual Workflow Pipeline (Infographic Bar) -->
                                <div class="p-4 rounded-xl border space-y-2.5"
                                     :class="darkMode ? 'bg-slate-800/30 border-slate-800' : 'bg-white border-slate-200/70 shadow-sm'">
                                    <div class="text-[0.6875rem] font-black text-slate-400 flex items-center gap-1.5">
                                        <span>🗺️ مخطط مسار وسير العمل البصري (Workflow Stages Pipeline):</span>
                                    </div>
                                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 pt-1">
                                        <template x-for="(stage, sIdx) in (proc.visualFlow || [])" :key="sIdx">
                                            <div class="p-2.5 rounded-xl border flex items-center gap-2.5 transition-all"
                                                 :class="darkMode ? 'bg-slate-800/60 border-slate-700 text-slate-300' : 'bg-slate-50 border-slate-200 text-slate-700'">
                                                <div class="w-7 h-7 rounded-lg bg-primary/10 text-primary dark:text-blue-400 font-bold flex items-center justify-center text-sm flex-shrink-0"
                                                     x-text="stage.icon">
                                                </div>
                                                <div class="overflow-hidden">
                                                    <div class="text-[0.5625rem] text-slate-400 font-bold font-mono" x-text="'مرحلة 0' + (sIdx + 1)"></div>
                                                    <div class="text-xs font-black truncate" x-text="stage.name"></div>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </div>

                                <!-- Pro-Tip Hint & Security Warning Callouts -->
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <!-- Smart Operator Hint -->
                                    <div x-show="proc.hint" 
                                         class="p-3.5 rounded-xl border flex items-start gap-3"
                                         :class="darkMode ? 'bg-amber-950/20 border-amber-800/40 text-amber-300' : 'bg-amber-50/80 border-amber-200 text-amber-900'">
                                        <span class="text-lg flex-shrink-0">💡</span>
                                        <div>
                                            <div class="text-[0.6875rem] font-black mb-0.5">تلميح تشغيلي ذكي (Pro-Tip):</div>
                                            <p class="text-xs leading-relaxed" x-text="proc.hint"></p>
                                        </div>
                                    </div>

                                    <!-- Security & Governance Warning -->
                                    <div x-show="proc.warning" 
                                         class="p-3.5 rounded-xl border flex items-start gap-3"
                                         :class="darkMode ? 'bg-rose-950/20 border-rose-800/40 text-rose-300' : 'bg-rose-50/80 border-rose-200 text-rose-900'">
                                        <span class="text-lg flex-shrink-0">⚠️</span>
                                        <div>
                                            <div class="text-[0.6875rem] font-black mb-0.5">ضابط أمني ولائحي حاسم:</div>
                                            <p class="text-xs leading-relaxed" x-text="proc.warning"></p>
                                        </div>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                                    <!-- Step-by-Step Flow (2 cols) -->
                                    <div class="lg:col-span-2 space-y-4">
                                        <div class="text-xs font-black text-slate-900 dark:text-white flex items-center justify-between">
                                            <div class="flex items-center gap-2">
                                                <span class="w-2 h-2 rounded-full bg-primary"></span>
                                                <span>خطوات التنفيذ المتسلسلة (Standard Workflow):</span>
                                            </div>
                                            <span class="text-[0.625rem] text-slate-400 font-mono" x-text="proc.steps.length + ' خطوات'"></span>
                                        </div>

                                        <div class="space-y-2.5 pr-2">
                                            <template x-for="(step, idx) in proc.steps" :key="idx">
                                                <div class="flex items-start gap-3 p-3 rounded-xl border text-xs group hover:border-primary/40 transition-all"
                                                     :class="darkMode ? 'bg-slate-800/40 border-slate-800 text-slate-300' : 'bg-white border-slate-100 text-slate-700 shadow-sm'">
                                                    <span class="w-6 h-6 rounded-lg bg-primary/10 text-primary dark:text-blue-400 font-bold flex items-center justify-center text-xs flex-shrink-0 font-mono group-hover:bg-primary-hover group-hover:text-white transition-all"
                                                          x-text="idx + 1">
                                                    </span>
                                                    <span class="leading-relaxed font-medium" x-text="step"></span>
                                                </div>
                                            </template>
                                        </div>
                                    </div>

                                    <!-- Prerequisites, Outputs & Governance (1 col) -->
                                    <div class="space-y-4">
                                        <!-- Prerequisites -->
                                        <div class="p-4 rounded-xl border space-y-2.5"
                                             :class="darkMode ? 'bg-slate-800/40 border-slate-800' : 'bg-white border-slate-200/80 shadow-sm'">
                                            <div class="text-xs font-black text-amber-600 dark:text-amber-400 flex items-center gap-1.5">
                                                <span>📌 المتطلبات السابقة والمدخلات:</span>
                                            </div>
                                            <ul class="space-y-1.5 text-xs text-slate-600 dark:text-slate-300">
                                                <template x-for="(req, i) in proc.prerequisites" :key="i">
                                                    <li class="flex items-start gap-2">
                                                        <span class="text-amber-500 font-bold">•</span>
                                                        <span x-text="req"></span>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>

                                        <!-- Outputs -->
                                        <div class="p-4 rounded-xl border space-y-2.5"
                                             :class="darkMode ? 'bg-slate-800/40 border-slate-800' : 'bg-white border-slate-200/80 shadow-sm'">
                                            <div class="text-xs font-black text-emerald-600 dark:text-emerald-400 flex items-center gap-1.5">
                                                <span>📄 المخرجات والوثائق الناتجة:</span>
                                            </div>
                                            <ul class="space-y-1.5 text-xs text-slate-600 dark:text-slate-300">
                                                <template x-for="(out, i) in proc.outputs" :key="i">
                                                    <li class="flex items-start gap-2">
                                                        <span class="text-emerald-500 font-bold">✓</span>
                                                        <span x-text="out"></span>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>

                                        <!-- Governance & Audit -->
                                        <div class="p-4 rounded-xl border space-y-2 text-xs"
                                             :class="darkMode ? 'bg-slate-800/20 border-slate-800/80 text-slate-400' : 'bg-slate-100/70 border-slate-200 text-slate-600'">
                                            <div class="font-bold text-slate-700 dark:text-slate-300 flex items-center gap-1.5">
                                                <span>🛡️ ضوابط الأمان والتدقيق:</span>
                                            </div>
                                            <p class="text-[0.6875rem] leading-relaxed" x-text="proc.governance"></p>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div>
                    </template>

                    <!-- Empty Search State -->
                    <div x-show="filteredProcedures.length === 0" 
                         class="p-12 text-center rounded-2xl border text-slate-400"
                         :class="darkMode ? 'bg-slate-900 border-slate-800' : 'bg-white border-slate-200'">
                        <div class="text-4xl mb-3">🔍</div>
                        <div class="text-sm font-bold text-slate-700 dark:text-slate-300">لم يتم العثور على أي إجراء يطابق بحثك</div>
                        <p class="text-xs text-slate-400 mt-1">جرّب استخدام كلمات مفتاحية أخرى أو اختر 'كافة الأنظمة'.</p>
                    </div>
                </div>

                <!-- ========================================================================= -->
                <!-- 🚀 مودال الرحلة الافتراضية التفاعلية مع المستخدم (VIRTUAL GUIDED TOUR MODAL) -->
                <!-- ========================================================================= -->
                <div x-show="activeTourModal" 
                     x-cloak
                     class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6"
                     @keydown.escape.window="closeTour()"
                     @keydown.arrow-left.window="prevTourStep()"
                     @keydown.arrow-right.window="nextTourStep()">
                    
                    <!-- Backdrop -->
                    <div class="fixed inset-0 bg-slate-950/80 backdrop-blur-md transition-opacity"
                         @click="closeTour()"></div>

                    <!-- Modal Body -->
                    <div class="relative w-full max-w-2xl rounded-3xl border overflow-hidden shadow-2xl transition-all z-10"
                         :class="darkMode ? 'bg-slate-900 border-slate-800 text-white' : 'bg-white border-slate-200 text-slate-900'">
                        
                        <template x-if="activeTourProcedure">
                            <div>
                                <!-- Tour Header -->
                                <div class="p-6 border-b flex items-start justify-between gap-4"
                                     :class="darkMode ? 'border-slate-800 bg-slate-800/50' : 'border-slate-100 bg-slate-50/80'">
                                    <div class="flex items-center gap-3">
                                        <div class="w-12 h-12 rounded-2xl bg-gradient-to-tr from-amber-500 to-orange-600 flex items-center justify-center text-white text-xl shadow-lg shadow-amber-900/30 flex-shrink-0">
                                            🚀
                                        </div>
                                        <div>
                                            <div class="flex items-center gap-2">
                                                <span class="px-2 py-0.5 rounded-full text-[0.625rem] font-mono font-bold bg-amber-500/20 text-amber-500"
                                                      x-text="activeTourProcedure.code"></span>
                                                <span class="text-xs font-bold text-slate-400"
                                                      x-text="activeTourProcedure.systemName"></span>
                                            </div>
                                            <h3 class="text-base font-black mt-1" x-text="activeTourProcedure.title"></h3>
                                        </div>
                                    </div>

                                    <button @click="closeTour()" 
                                            class="w-8 h-8 rounded-full flex items-center justify-center text-slate-400 hover:text-slate-600 hover:bg-slate-200 dark:hover:bg-slate-800 transition-all flex-shrink-0">
                                        ✕
                                    </button>
                                </div>

                                <!-- Progress Bar & Step Counter -->
                                <div class="px-6 pt-4 pb-2">
                                    <div class="flex items-center justify-between text-xs font-bold text-slate-400 mb-2">
                                        <span>
                                            الخطوة <span class="text-amber-500 font-mono font-black" x-text="currentTourStep + 1"></span> من <span class="font-mono" x-text="activeTourProcedure.steps.length"></span>
                                        </span>
                                        <span class="font-mono text-primary" 
                                              x-text="Math.round(((currentTourStep + 1) / activeTourProcedure.steps.length) * 100) + '% مكتمل'"></span>
                                    </div>
                                    <div class="w-full h-2 rounded-full overflow-hidden"
                                         :class="darkMode ? 'bg-slate-800' : 'bg-slate-100'">
                                        <div class="h-full bg-gradient-to-r from-primary to-primary-dark transition-all duration-300 rounded-full"
                                             :style="'width: ' + (((currentTourStep + 1) / activeTourProcedure.steps.length) * 100) + '%'"></div>
                                    </div>
                                </div>

                                <!-- Step Content Stage -->
                                <div class="p-6 space-y-5">
                                    <!-- Current Step Card -->
                                    <div class="p-5 rounded-2xl border flex items-start gap-4 transition-all"
                                         :class="darkMode ? 'bg-slate-800/60 border-slate-700' : 'bg-blue-50/40 border-blue-100 shadow-sm'">
                                        <div class="w-12 h-12 rounded-2xl bg-gradient-to-tr from-primary to-primary-dark text-white font-mono font-black text-lg flex items-center justify-center flex-shrink-0 shadow-md">
                                            <span x-text="currentTourStep + 1"></span>
                                        </div>
                                        <div class="space-y-1">
                                            <div class="text-[0.6875rem] font-black text-primary dark:text-blue-400">إجراء الخطوة الحالية:</div>
                                            <p class="text-sm font-bold leading-relaxed text-slate-800 dark:text-slate-100"
                                               x-text="activeTourProcedure.steps[currentTourStep]"></p>
                                        </div>
                                    </div>

                                    <!-- Interactive Pro-Tip Hint for the Step -->
                                    <div class="p-4 rounded-2xl border flex items-start gap-3"
                                         :class="darkMode ? 'bg-amber-950/20 border-amber-800/40 text-amber-200' : 'bg-amber-50 border-amber-200/80 text-amber-900'">
                                        <span class="text-2xl flex-shrink-0">💡</span>
                                        <div class="space-y-1">
                                            <div class="text-xs font-black text-amber-600 dark:text-amber-400">تلميح تشغيلي لهذه الخطوة (Pro-Tip):</div>
                                            <p class="text-xs leading-relaxed" 
                                               x-text="activeTourProcedure.hint || 'تأكد من مطابقة المدخلات مع الوثائق الرسمية لتفادي أخطاء التدقيق لاحقاً.'"></p>
                                        </div>
                                    </div>

                                    <!-- Security & Audit Safeguard Note -->
                                    <div class="p-4 rounded-2xl border flex items-start gap-3"
                                         :class="darkMode ? 'bg-slate-800/40 border-slate-800 text-slate-300' : 'bg-slate-100/70 border-slate-200 text-slate-700'">
                                        <span class="text-xl flex-shrink-0">🛡️</span>
                                        <div class="space-y-0.5">
                                            <div class="text-[0.6875rem] font-black text-slate-400">ضابط الحوكمة والأمان في المنظومة:</div>
                                            <p class="text-xs leading-relaxed" 
                                               x-text="activeTourProcedure.governance"></p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Tour Footer Controls -->
                                <div class="p-6 border-t flex flex-col sm:flex-row items-center justify-between gap-4"
                                     :class="darkMode ? 'border-slate-800 bg-slate-800/30' : 'border-slate-100 bg-slate-50/50'">
                                    
                                    <!-- Execute Action in System Directly -->
                                    <button @click="executeStepAction(activeTourProcedure)"
                                            class="px-4 py-2.5 rounded-xl text-xs font-bold bg-primary/15 hover:bg-primary/25 text-primary dark:text-blue-400 border border-primary/30 transition-all flex items-center gap-2 w-full sm:w-auto justify-center">
                                        <span>الانتقال للتطبيق العملي بالمنظومة ↗</span>
                                    </button>

                                    <div class="flex items-center gap-3 w-full sm:w-auto justify-end">
                                        <!-- Previous Step Button -->
                                        <button @click="prevTourStep()"
                                                :disabled="currentTourStep === 0"
                                                class="px-4 py-2.5 rounded-xl text-xs font-bold border transition-all flex items-center gap-1 disabled:opacity-40 disabled:cursor-not-allowed"
                                                :class="darkMode ? 'border-slate-700 text-slate-300 hover:bg-slate-800' : 'border-slate-200 text-slate-700 hover:bg-slate-100'">
                                            <span>⬅️ السابق</span>
                                        </button>

                                        <!-- Next Step / Finish Button -->
                                        <button @click="nextTourStep()"
                                                class="px-5 py-2.5 rounded-xl text-xs font-bold bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20 hover:scale-105 transition-all flex items-center gap-2">
                                            <span x-text="currentTourStep < activeTourProcedure.steps.length - 1 ? 'الخطوة التالية ➡️' : '✅ إتمام الجولة التفاعلية'"></span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

            </div>

<script>
    function sopDirectory() {
        return {
                    activeSopSystem: 'all',
                    sopSearch: '',
                    expandedSop: 'SOP-STU-01',
                    activeTourModal: false,
                    activeTourProcedure: null,
                    currentTourStep: 0,
                    startTour(proc) {
                        this.activeTourProcedure = proc;
                        this.currentTourStep = 0;
                        this.activeTourModal = true;
                    },
                    closeTour() {
                        this.activeTourModal = false;
                        this.activeTourProcedure = null;
                        this.currentTourStep = 0;
                    },
                    nextTourStep() {
                        if (!this.activeTourProcedure) return;
                        if (this.currentTourStep < this.activeTourProcedure.steps.length - 1) {
                            this.currentTourStep++;
                        } else {
                            this.closeTour();
                            if (window._academicApp && typeof window._academicApp.showToast === 'function') {
                                window._academicApp.showToast('أحسنت! أتممت بنجاح جولة المحاكاة التفاعلية للإجراء.', 'success');
                            } else if (typeof showToast === 'function') {
                                showToast('أحسنت! أتممت بنجاح جولة المحاكاة التفاعلية للإجراء.', 'success');
                            }
                        }
                    },
                    prevTourStep() {
                        if (this.currentTourStep > 0) {
                            this.currentTourStep--;
                        }
                    },
                    // Runs a no-argument method of the root app component by name ('loadCourses()').
                    // Only that exact shape is accepted, so no arbitrary string is ever evaluated.
                    runAction(action) {
                        const match = /^([A-Za-z_$][\w$]*)\(\)$/.exec(String(action || '').trim());
                        if (!match) return;
                        const root = window._academicApp || ((window.Alpine && Alpine.$data) ? Alpine.$data(document.documentElement) : null);
                        if (root && typeof root[match[1]] === 'function') {
                            try { root[match[1]](); } catch (e) { console.warn('Action error:', e); }
                        } else {
                            console.warn('Unknown procedure action:', action);
                        }
                    },
                    executeStepAction(proc) {
                        const target = proc.targetSection;
                        const action = proc.targetAction;
                        this.closeTour();
                        if (window._academicApp) { window._academicApp.currentSection = target; }
                        if (action) {
                            setTimeout(() => this.runAction(action), 150);
                        }
                    },
                    systems: [
                        { id: 'all', name: 'كافة الأنظمة', icon: '🌟' },
                        { id: 'students', name: 'القبول وشؤون الطلاب', icon: '🎓' },
                        { id: 'attendance', name: 'الحضور والإنذارات', icon: '⏱️' },
                        { id: 'curriculum', name: 'المقررات والخطة الدراسية', icon: '📚' },
                        { id: 'exams', name: 'الامتحانات والكنترول', icon: '📝' },
                        { id: 'progression', name: 'الترحيل والترقية السنوية', icon: '🔄' },
                        { id: 'branches', name: 'الفروع والمقرات والعقارات', icon: '🏛️' },
                        { id: 'security', name: 'المستخدمين والأمن والصلاحيات', icon: '🛡️' },
                        { id: 'settings', name: 'الإعدادات والهيكل الإداري', icon: '⚙️' },
                        { id: 'monitoring', name: 'مراقبة العمليات وصحة الخادم', icon: '📊' },
                        { id: 'academic', name: 'الأعوام والقواعد', icon: '🧭' },
                        { id: 'marks', name: 'رصد الدرجات والاعتماد', icon: '🧮' },
                        { id: 'results', name: 'النتائج والترفيع', icon: '🎓' },
                        { id: 'import', name: 'استيراد السجلات التاريخية', icon: '📥' },
                        { id: 'documents', name: 'الوثائق الرسمية', icon: '📜' },
                        { id: 'reports', name: 'التقارير والإحصائيات', icon: '📈' },
                        { id: 'teachers', name: 'شؤون المعلمين', icon: '📋' },
                        { id: 'books', name: 'مخزن الكتب المدرسية', icon: '📦' },
                        { id: 'videos', name: 'الفيديوهات', icon: '🎬' },
                        { id: 'digital_books', name: 'المكتبة الرقمية', icon: '📖' },
                        { id: 'warehouse', name: 'المخازن والجرد', icon: '📦' },
                        { id: 'tasks', name: 'لوحة المهام', icon: '📋' }
                    ],
                    procedures: [
                        {
                            code: 'SOP-STU-01',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تسجيل وقيد طالب جديد والتحقق من الوثائق والرقم الوطني',
                            badge: 'دوري أساسي',
                            badgeColor: 'emerald',
                            role: 'مسؤول القبول وشؤون الطلاب / مسجل الفرع',
                            targetSection: 'students',
                            targetAction: 'openNewStudentModal()',
                            targetLabel: 'الانتقال لشاشة تسجيل طالب جديد ↗',
                            objective: 'إدخال واستيفاء ملف الطالب الجديد، والتحقق التلقائي من عدم تكرار الرقم الوطني، واحتساب سن القبول القانوني، وتسكينه بفرعه وشعبته المعتمدة.',
                            hint: 'تأكد من إدخال الرقم الوطني الليبي المكون من 12 رقماً بشكل صحيح أولاً؛ سيقوم النظام فوراً بفحص التكرار وتحديد تاريخ الميلاد والنوع آلياً دون كتابة يدوية.',
                            warning: 'يمنع النظام قطعياً قبول أي طالب يقل عمره عن الحد الأدنى اللائحي المعتمد في إعدادات المنظومة.',
                            visualFlow: [
                                { name: 'فحص الهوية', icon: '🪪' },
                                { name: 'بيانات القيد', icon: '✍️' },
                                { name: 'رفع الوثائق', icon: '📂' },
                                { name: 'توليد الرقم والباركود', icon: '🎯' }
                            ],
                            prerequisites: [
                                'صورة واضحة من بطاقة الهوية الوطنية أو جواز السفر',
                                'شهادة المؤهل السابق أو استمارة إتمام المرحلة مصدقة',
                                'إقرار ولي الأمر متضمناً أرقام الاتصال والعنوان المعتمد'
                            ],
                            steps: [
                                'من القائمة الجانبية افتح «سجل الطلاب» واضغط «إضافة طالب جديد».',
                                'الخطوة 1: الاسم الرباعي واسم الأم والجنسية والرقم الوطني (12 رقماً) وتاريخ الميلاد ومكانه.',
                                'الخطوة 2: المرحلة وصفة القيد (نظامي أو انتساب) وهاتف الطالب وهاتف ولي الأمر والعنوان.',
                                'الخطوة 3: صورة الطالب وتوقيعه، بالكاميرا أو برفع ملف.',
                                'الخطوة 4: فصيلة الدم والحالة الصحية.',
                                'الخطوة 5: رفع المستندات الإلزامية ثم «اعتماد التسجيل»، فيصدر رقم القيد. إن نقص شيء فاضغط «حفظ كمسودة».',
                                'إذا تعذّر التسجيل المباشر تظهر الأسباب ويُرفع «طلب تسجيل استثنائي». لا تصدر بطاقة الطالب قبل صدور رقم القيد (منذ 2.45.1).'
                            ],
                            outputs: [
                                'ملف طالب برقم قيد'
                            ],
                            governance: 'يخضع الإجراء للتحقق التلقائي الصارم من منع تكرار الرقم الوطني، ويتم توثيق هوية المستخدم الذي أجرى القيد في سجل التدقيق المركزي (Audit Log).'
                        },
                        {
                            code: 'SOP-STU-02',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'فحص وتدقيق جودة بيانات الطلاب ووثائقهم (Data Quality Audit)',
                            badge: 'رقابي دوري',
                            badgeColor: 'teal',
                            role: 'مدقق جودة البيانات / المسجل العام',
                            targetSection: 'data_quality',
                            targetAction: 'loadDataQualityAudit()',
                            targetLabel: 'الانتقال لمركز تدقيق جودة البيانات ↗',
                            objective: 'الكشف المبكر عن النواقص في ملفات الطلاب (نقص الوثائق، أرقام وطنية غير مكتملة، بيانات أولياء أمور ناقصة) لتصحيحها قبل الامتحانات.',
                            hint: 'شغّل هذا الفحص أسبوعياً لتوليد كشوف النواقص وإرسال رسائل تذكير لأولياء الأمور لاستكمال المستندات قبل موعد إغلاق الكنترول. عند فتح وثيقة من ملف الطالب على اتصال بطيء انتظر حتى دقيقتين قبل إعادة المحاولة (منذ 2.23.5).',
                            warning: 'لا يُسمح بإصدار رقم جلوس أو كشف درجات نهائي لأي طالب لديه حالة نزاهة بيانات غير مكتملة.',
                            visualFlow: [
                                { name: 'المسح الآلي', icon: '🔍' },
                                { name: 'حصر النواقص', icon: '⚠️' },
                                { name: 'التواصل الميداني', icon: '📞' },
                                { name: 'إغلاق الثغرات', icon: '✅' }
                            ],
                            prerequisites: [
                                'وجود سجلات طلاب مقيدين في العام الدراسي الحالي'
                            ],
                            steps: [
                                'من القائمة الجانبية، اختر قسم (جودة البيانات).',
                                'حدد الحقول المطلوب فحصها (صورة الهوية، الرقم الوطني، أرقام هواتف أولياء الأمور).',
                                'انقر على زر (بدء الفحص والتدقيق الآلي).',
                                'استعراض تقرير النواقص التراكمي وتصنيفها حسب الفرع والشعبة.',
                                'طباعة كشف الفرع بزر (طباعة الكشف الرسمي)، أو تصديره ملف CSV. ما زاد على 1000 طالب يُصدَّر ولا يُطبع، فاختر فرعاً قبل الطباعة.',
                                'إرسال إشعارات استكمال للطلاب والفروع المعنية.'
                            ],
                            outputs: ['تقرير فحص نزاهة السجلات الأكاديمية', 'كشف إشعارات استكمال النواقص الميدانية'],
                            governance: 'لا يُسمح بإصدار رقم جلوس أو كشف درجات نهائي لأي طالب لديه حالة نزاهة بيانات غير مكتملة.'
                        },
                        {
                            code: 'SOP-STU-03',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'إدارة مسارات وسير عمل الاعتمادات والتحويلات الطلابية (Workflow)',
                            badge: 'اعتمادي',
                            badgeColor: 'indigo',
                            role: 'مدير شؤون الطلاب / عميد المعهد / الإدارة المركزية',
                            targetSection: 'student_workflow',
                            targetAction: 'loadWorkflowData()',
                            targetLabel: 'الانتقال لمركز سير العمل والاعتمادات ↗',
                            objective: 'البت الإداري في طلبات الطلاب المعلقة (إيقاف القيد، النقل بين الفروع، طلبات إعادة القيد، وتغيير الشعب).',
                            hint: 'عمليات النقل بين الفروع تمر بدورة موافقة ثلاثية (موافقة الفرع المنقول منه، ثم موافقة الفرع المستقبل، ثم مصادقة الإدارة العامة).',
                            warning: 'يمنع النظام الطالب المنقول من الحضور أو رصد درجاته في الفرع الجديد حتى اكتمال كافة مراحل دورة النقل الرسمية.',
                            visualFlow: [
                                { name: 'تقديم الطلب', icon: '📝' },
                                { name: 'موافقة المصدر', icon: '🏛️' },
                                { name: 'قبول المستقبل', icon: '🤝' },
                                { name: 'اعتماد المقر العام', icon: '⭐' }
                            ],
                            prerequisites: [
                                'طلب رسمي مقدم من الطالب عبر نافذة الخدمات الطلابية أو الفرع',
                                'لا يُقيَّد الطالب أصلاً قبل رفع مستنداته الإلزامية مع نموذج الإضافة (يظهر النقص في النموذج ويرفض الخادم القيد). ولا يُعتمد قيد طالب جديد إلا باكتمال بياناته الإلزامية ومستنداته الموجودة فعلياً: الشهادة الإعدادية وشهادة الميلاد للّيبي، ويُضاف إليها جواز السفر والإقامة لغير الليبي. عند النقص يرفض النظام الاعتماد ويذكر النواقص تحديداً ويوجّه إلى ملف الطالب'
                            ],
                            steps: [
                                'الانتقال إلى قسم (سير العمل والاعتمادات) من القائمة الجانبية أو جرس التنبيهات.',
                                'فرز المعاملات المعلقة حسب نوع الطلب (نقل، تأجيل، إيقاف، انسحاب).',
                                'معاينة المبررات والمستندات المرفقة مع الطلب والاطلاع على الموقف الأكاديمي والمالي للطالب.',
                                'اتخاذ القرار: (اعتماد الطلب والترحيل الآلي) أو (رفض الطلب مع تدوين السبب الرسمي).',
                                'يُرسل النظام إشعاراً آلياً للطالب وفرعه بنتيجة المعاملة ويسجل القرار في ملف الطالب.'
                            ],
                            outputs: ['قرار إداري معتمد ومؤرخ', 'تحديث تلقائي لحالة قيد الطالب وفرعه'],
                            governance: 'تتطلب قرارات نقل الفروع موافقة طرفي النقل (فرع الأصل والفرع المستقبل) ومصادقة المسجل العام.'
                        },
                        {
                            code: 'SOP-STU-04',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'استخراج السجل الأكاديمي والملف الشامل 360° وإفادات القيد المائية',
                            badge: 'خدمي فوري',
                            badgeColor: 'amber',
                            role: 'موظف شؤون الطلاب / سكرتارية المعهد',
                            targetSection: 'student_file',
                            targetAction: '',
                            targetLabel: 'الانتقال للملف الأكاديمي الشامل ↗',
                            objective: 'استخراج السجل التاريخي الشامل لمسيرة الطالب وطباعة إفادات القيد وشهادات حسن السيرة المعتمدة برمز QR مشفر.',
                            hint: 'كل وثيقة تصدر بختم مائي رقمي ورمز QR مشفر بتوقيع HMAC-SHA256؛ يمكن لأي جهة مسح الكود والتأكد من صحتها فورا.',
                            warning: 'لا يمكن طباعة أي وثيقة رسمية إلا بعد التحقق من أن الطالب في حالة قيد نشطة وغير مفصول أكاديمياً أو تأديبياً.',
                            visualFlow: [
                                { name: 'البحث عن الطالب', icon: '🔎' },
                                { name: 'معاينة السجل 360°', icon: '📊' },
                                { name: 'توليد الختم الرقمي', icon: '🔏' },
                                { name: 'الطباعة المائية', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'رقم الطالب الدراسي أو الرقم الوطني'
                            ],
                            steps: [
                                'الانتقال لقسم (الملف الأكاديمي الشامل).',
                                'البحث عن الطالب عبر إدخال الرقم الدراسي، الاسم، أو الرقم الوطني.',
                                'معاينة ملف الطالب التفاعلي 360° (الدرجات، الحضور والغياب، الإنذارات، الوثائق، والرسوم).',
                                'اختيار نوع الوثيقة المطلوبة (إفادة قيد رسمية / كشف درجات تراكمي / شهادة حسن سيرة).',
                                'شهادة حسن السيرة لا تصدر لطالب لديه إنذار نهائي مسجل في سجله السلوكي؛ تظهر رسالة المنع ولا تُسجَّل وثيقة.',
                                'توليد المستند وتأكيد كود التحقق الرقمي (QR Verification) ثم الطباعة؛ الرابط المطبوع يفتح صفحة التحقق العامة. أسماء الموقّعين وصفاتهم من مسميات التوقيعات المركزية، والخانة الموقوفة لا تُطبع.'
                            ],
                            outputs: ['إفادة قيد رسمية معتمدة برمز QR كودي مشفر', 'كشف سجل أكاديمي تفصيلي'],
                            governance: 'تطبع المستندات الرسمية بالختم الرقمي ورمز التحقق الآلي لمنع التزوير والتلاعب.'
                        },
                        {
                            code: 'SOP-ATT-01',
                            system: 'attendance',
                            systemName: 'الحضور والإنذارات',
                            title: 'رصد الحضور اليومي والرصد الميداني دون إنترنت (Offline Sync)',
                            badge: 'إلزامي يومي',
                            badgeColor: 'sky',
                            role: 'أستاذ المقرر / مراقب الفرع الأكاديمي',
                            targetSection: 'attendance',
                            targetAction: 'loadAttendanceSheet()',
                            targetLabel: 'الانتقال لشاشة رصد الحضور والغياب ↗',
                            objective: 'توثيق الحضور والغياب بدقة لكل محاضرة ومقرر وشعبة على مستوى كافة الفروع، مع دعم العمل أوفلاين.',
                            hint: 'في حال انقطاع الإنترنت داخل القاعة الدراسية، سيتحول النظام تلقائياً للوضع غير المتصل (Offline Mode) ويخزن الكشف في المتصفح، ثم يرفعه تلقائياً فور عودة الشبكة.',
                            warning: 'لا يُعدَّل غياب يوم سبق صدور إنذار للطالب. التعديل بعده لمدير الفرع، ويُسجَّل في التدقيق.',
                            visualFlow: [
                                { name: 'اختيار الشعبة', icon: '👥' },
                                { name: 'الرصد السريع', icon: '⏱️' },
                                { name: 'حفظ محلي / سحابي', icon: '💾' },
                                { name: 'المزامنة التلقائية', icon: '🔄' }
                            ],
                            prerequisites: [
                                'صلاحية رصد الحضور attendance.record'
                            ],
                            steps: [
                                'من القائمة الجانبية افتح «الحضور والغياب».',
                                'اختر المرحلة وتأكد من التاريخ.',
                                'اضغط «تحديد الكل حاضرين»، ثم غيّر حالة من غاب أو تأخر واكتب السبب إن عُرف.',
                                'راجع أعداد الحاضرين والغائبين والمتأخرين.',
                                'اضغط «حفظ وتثبيت سجل الحضور الآن».',
                                'للرصد بالبطاقة اضغط «مسح بطاقة الطالب (QR)» واختر حضوراً أو انصرافاً.'
                            ],
                            outputs: [
                                'سجل حضور اليوم باسم من رصده'
                            ],
                            governance: 'الحضور يومي لا يرتبط بمقرر، وتُحسب منه نسبة الغياب والإنذارات.'
                        },
                        {
                            code: 'SOP-ATT-02',
                            system: 'attendance',
                            systemName: 'الحضور والإنذارات',
                            title: 'نسبة الغياب والإنذارات (5%، 10%، 15%، 20%)',
                            badge: 'آلي ذكي',
                            badgeColor: 'rose',
                            role: 'النظام تلقائياً / مدير الفرع',
                            targetSection: 'attendance',
                            targetAction: '',
                            targetLabel: 'معاينة سجل الإنذارات وحالات الغياب ↗',
                            objective: 'حساب نسبة غياب كل طالب وإصدار الإنذار عند بلوغ الحد.',
                            hint: 'النسبة هي أيام الغياب بدون عذر مقسومة على أيام الدراسة المسجلة في الفرع، ولا تقل أيام الدراسة عن 60 يوماً. الغياب بعذر لا يدخل في النسبة. يعمل الحساب كل يوم تلقائياً.',
                            warning: 'بعد صدور الإنذار لا يُعدَّل غياب الأيام التي سبقته إلا بصلاحية مدير الفرع. حد الغياب المانع من الامتحان يُضبط في «قواعد الأعوام».',
                            visualFlow: [
                                { name: 'رصد الساعات', icon: '⏳' },
                                { name: 'حساب النسبة', icon: '🧮' },
                                { name: 'توليد الإنذار', icon: '⚠️' },
                                { name: 'إخطار الكنترول', icon: '🚫' }
                            ],
                            prerequisites: [
                                'رصد الحضور كل يوم دراسي'
                            ],
                            steps: [
                                'من «الحضور والغياب» افتح تبويب «الطلاب كثيري الغياب والإنذارات».',
                                '5% أو 3 أيام: إنذار أول.',
                                '10% أو 6 أيام: إنذار ثانٍ.',
                                '15% أو 9 أيام: إنذار نهائي.',
                                '20% أو 12 يوماً: إشعار بالحرمان.',
                                'يصدر كل مستوى مرة واحدة للطالب في العام، ويمكن إصداره وطباعته من الشاشة نفسها.'
                            ],
                            outputs: [
                                'إنذار مرقم في ملف الطالب'
                            ],
                            governance: 'تُحسب الأيام من سجل الحضور وحده، وكل إنذار مسجل في التدقيق.'
                        },
                        {
                            code: 'SOP-ATT-03',
                            system: 'attendance',
                            systemName: 'الحضور والإنذارات',
                            title: 'تقديم عذر الغياب والبت فيه',
                            badge: 'لائحي',
                            badgeColor: 'emerald',
                            role: 'مسجل الفرع (تقديم) / الإدارة العامة (قرار)',
                            targetSection: 'excuses',
                            targetAction: 'loadCentralExcuses()',
                            targetLabel: 'الانتقال لمركز تدقيق الأعذار الطبية ↗',
                            objective: 'تحويل الغياب بدون عذر إلى غياب بعذر بعد قبول المستند.',
                            hint: 'عند قبول العذر تتحول أيام الغياب بدون عذر داخل مدته إلى غياب بعذر، فتنخفض نسبة الغياب. أيام الحضور والتأخر لا تتغير.',
                            warning: 'القرار في العذر للإدارة العامة، ولا يتغير بعد صدوره.',
                            visualFlow: [
                                { name: 'استلام التقرير الطبي', icon: '🩺' },
                                { name: 'تدقيق المستند', icon: '🔍' },
                                { name: 'اعتماد العذر', icon: '✍️' },
                                { name: 'تعديل النسبة آلياً', icon: '📉' }
                            ],
                            prerequisites: [
                                'صلاحية attendance.record للتقديم، وstudents.approve_hq للقرار',
                                'تقرير طبي أو مستند رسمي (PDF أو صورة، حتى 5 ميجابايت)'
                            ],
                            steps: [
                                'من ملف الطالب افتح تبويب «الأعذار».',
                                'حدد أول يوم وآخر يوم، واكتب السبب، وأرفق المستند.',
                                'اضغط «تقديم طلب العذر». يظهر الطلب أسفل الشاشة وحالته قيد المراجعة.',
                                'تفتح الإدارة العامة شاشة الأعذار وتعاين المستند، ثم تقبل العذر أو ترفضه مع ملاحظة. القبول يشمل أول يوم في العذر وآخر يوم فيه، ولو كان يوماً واحداً.'
                            ],
                            outputs: [
                                'عذر مقبول أو مرفوض في ملف الطالب'
                            ],
                            governance: 'يبقى المستند واسم من قرر في ملف الطالب.'
                        },
                        {
                            code: 'SOP-CUR-01',
                            system: 'curriculum',
                            systemName: 'المقررات والخطة الدراسية',
                            title: 'إعداد الخطة الدراسية وتوصيف المقررات والساعات المعتمدة',
                            badge: 'تأسيسي',
                            badgeColor: 'purple',
                            role: 'عميد المعهد / رئيس قسم المناهج والتعليم',
                            targetSection: 'curriculum',
                            targetAction: 'loadCourses()',
                            targetLabel: 'الانتقال لشجرة المقررات والمناهج ↗',
                            objective: 'بناء وتحديث شجرة المقررات الدراسية، تحديد المتطلبات السابقة، وتوزيع الساعات النظرية والتطبيقية.',
                            hint: 'يمكن تحديد مقررات كمتطلبات سابقة (Prerequisites) لضمان عدم تمكين الطالب من التسجيل في مادة متقدمة إلا بعد نجاحه في الأساسية.',
                            warning: 'تعديل درجات أي مقرر بعد بدء العام الدراسي يتطلب مصادقة خاصة من مجلس الإدارة المركزية.',
                            visualFlow: [
                                { name: 'توصيف المقرر', icon: '📘' },
                                { name: 'توزيع الدرجات', icon: '🎯' },
                                { name: 'المتطلبات السابقة', icon: '🔗' },
                                { name: 'الاعتماد المركزي', icon: '🏛️' }
                            ],
                            prerequisites: [
                                'اعتماد الخطة الأكاديمية من مجلس إدارة المعهد'
                            ],
                            steps: [
                                'الانتقال لقسم (المناهج والمقررات).',
                                'إضافة مقرر جديد أو تعديل مقرر حالي.',
                                'تحديد كود المادة (مثل QUR-101)، الاسم الرسمي، عدد الساعات، والدرجة الصغرى والكبرى وأعمال السنة.',
                                'تحديد المتطلبات السابقة (Prerequisites) لضمان عدم قيد الطالب بالمقرر إلا بعد اجتياز متطلبه.',
                                'حفظ المقرر وربطه بالفصول الدراسية المناسبة في الهيكل الأكاديمي.'
                            ],
                            outputs: ['شجرة مقررات معتمدة ومبرمجة في النظام'],
                            governance: 'أي تعديل في درجات المقررات أو ساعاتها ينعكس على لوائح الدرجات في كافة الفروع بالتزامن.'
                        },
                        {
                            code: 'SOP-CUR-02',
                            system: 'curriculum',
                            systemName: 'المقررات والخطة الدراسية',
                            title: 'إنشاء الشعب الدراسية وتسكين الطلاب وفق الطاقة الاستيعابية',
                            badge: 'فصلي',
                            badgeColor: 'blue',
                            role: 'المسجل العام / مسجل الفرع الأكاديمي',
                            targetSection: 'academic_structure',
                            targetAction: 'loadAcademicStructureData()',
                            targetLabel: 'الانتقال للهيكل الأكاديمي والفصول ↗',
                            objective: 'فتح الشعب الدراسية للفصل الحالي، وتوزيع الطلاب بالتساوي مع مراعاة الطاقة الاستيعابية للقاعات.',
                            hint: 'استخدم ميزة (التسكين التلقائي) لتوزيع الطلاب حسب الترتيب الأبجدي أو الأرقام الدراسية على الشعب بالتساوي بضغطة زر واحدة.',
                            warning: 'يمنع النظام تجاوز الطاقة القصوى المقررة للقاعة المحددة في بيانات مبنى الفرع.',
                            visualFlow: [
                                { name: 'إنشاء الشعبة', icon: '🏷️' },
                                { name: 'تحديد الطاقة', icon: '🚪' },
                                { name: 'التسكين الذكي', icon: '👥' },
                                { name: 'كشوف الأسماء', icon: '📋' }
                            ],
                            prerequisites: [
                                'تجهيز قاعات الفرع وتحديد طاقتها في دليل الفروع'
                            ],
                            steps: [
                                'الدخول لقسم (الهيكل الأكاديمي والفصول).',
                                'اختيار الفرع والمستوى الدراسي، ثم الضغط على (إنشاء شعبة دراسية جديدة).',
                                'تحديد مسمى الشعبة (أ، ب، ج)، والفترة (صباحي / مسائي)، والحد الأقصى للطلاب.',
                                'إجراء التسكين التلقائي للطلاب غير المسكنين أو النقل اليدوي لشعبة محددة.',
                                'اعتماد القوائم النهائية لكل شعبة وطباعة كشف الأسماء الأولي.'
                            ],
                            outputs: ['شعب دراسية نشطة', 'قوائم توزيع الطلاب على القاعات الدراسية'],
                            governance: 'يحظر النظام تجاوز الطاقة القصوى المقررة للقاعة حفاظاً على جودة التحصيل الميداني.'
                        },
                        {
                            code: 'SOP-EXM-01',
                            system: 'exams',
                            systemName: 'الامتحانات والكنترول',
                            title: 'الرصد السريع لدرجات الامتحانات وأعمال السنة (First Eye Step)',
                            badge: 'كنترول دوري',
                            badgeColor: 'teal',
                            role: 'أستاذ المقرر / عضو لجنة الكنترول',
                            targetSection: 'grades',
                            targetAction: 'loadGradeBatches()',
                            targetLabel: 'الانتقال لشاشة الكنترول ورصد الدرجات ↗',
                            objective: 'إدخال درجات أعمال السنة والامتحانات النهائية التحريرية والشفوية وفق توزيع الدرجات الرسمي الليبي.',
                            hint: 'شاشة الرصد السريع تدعم استخدام أزرار لوحة المفاتيح (Enter للنزول للسطر التالي، و Tab للانتقال للخانة التالية) لتسريع رصد مئات الطلاب بدقائق.',
                            warning: 'يمنع النظام إدخال أي درجة تتجاوز النهاية العظمى للمادة أو أقل من الصفر مع تنبيه فوري باللون الأحمر.',
                            visualFlow: [
                                { name: 'اختيار المادة', icon: '📚' },
                                { name: 'إدخال الدرجات', icon: '⌨️' },
                                { name: 'المراجعة اللحظية', icon: '👁️' },
                                { name: 'إرسال الحزمة (Eye 1)', icon: '📤' }
                            ],
                            prerequisites: [
                                'فتح نافذة رصد الدرجات في التقويم الرسمي للعام الحالي'
                            ],
                            steps: [
                                'الدخول لقسم (الامتحانات والكنترول).',
                                'اختيار المادة والشعبة والفصل والدور (دور أول / دور ثانٍ).',
                                'فتح جدول الرصد وإدخال درجات كل طالب (أعمال سنة + تحريري + شفوي).',
                                'يقوم محرك الدرجات الليبي باحتساب المجموع الكلي، النسبة المئوية، والتقدير تلقائياً.',
                                'الضغط على زر (حفظ مسودة) للتعديل لاحقاً، أو (إرسال الحزمة للاعتماد النهائي) لنقلها للعين الثانية.'
                            ],
                            outputs: ['حزمة درجات مرصودة برقم تسلسلي', 'كشف الدرجات الأولي للكنترول'],
                            governance: 'تخضع العملية لقاعدة التوقيع المزدوج؛ فالراصد لا يمكنه اعتماد درجاته بنفسه إطلاقاً لمنع التلاعب.'
                        },
                        {
                            code: 'SOP-EXM-02',
                            system: 'exams',
                            systemName: 'الامتحانات والكنترول',
                            title: 'مراجعة واعتماد حزم الدرجات وقفل المواد نهائياً (Four-Eyes Principle)',
                            badge: 'اعتماد سيادي',
                            badgeColor: 'rose',
                            role: 'رئيس لجنة الامتحانات / مدير الفرع / العميد',
                            targetSection: 'exam_approvals',
                            targetAction: 'loadPendingBatches()',
                            targetLabel: 'الانتقال لمركز اعتماد وقفل الدرجات ↗',
                            objective: 'فحص درجات المادة، التأكد من النزاهة الإحصائية، واعتماد حزمة الدرجات وقفلها برمجياً لمنع أي تعديل رجعي.',
                            hint: 'يُظهر النظام إحصائيات فورية لنسبة النجاح، أعلى درجة، أقل درجة، ومعدل الشعبة لمساعدة المعتمد على اتخاذ القرار السليم.',
                            warning: 'بمجرد الضغط على (قفل واعتماد نهائي)، تصبح الدرجات قطعية ولا يمكن تعديلها إلا بمحضر طعن رسمي مسبب ومصادق من العمادة.',
                            visualFlow: [
                                { name: 'استلام الحزمة', icon: '📥' },
                                { name: 'التدقيق الإحصائي', icon: '📊' },
                                { name: 'الاعتماد (Eye 2)', icon: '🛡️' },
                                { name: 'القفل والتشفير', icon: '🔒' }
                            ],
                            prerequisites: [
                                'إرسال حزمة الدرجات من قبل الراصد (اكتمال رصد كافة طلاب الشعبة)'
                            ],
                            steps: [
                                'الانتقال لشاشة (اعتماد الامتحانات والكنترول).',
                                'استعراض الحزم المعلقة الواردة من أعضاء هيئة التدريس ولجان الكنترول.',
                                'فتح كشف المراجعة المقارن وفحص أي حالات شاذة أو درجات حرجة.',
                                'النقر على زر (اعتماد وترحيل كشف الدرجات للنتائج العامة).',
                                'قفل المادة بصورة نهائية؛ حيث تتغير حالتها إلى LOCKED وتُسجل الحركة في السجل الجنائي المشفر.'
                            ],
                            outputs: ['نتائج نهائية معتمدة ومقفلة', 'تحديث السجلات التراكمية للطلاب المعدل العام GPA'],
                            governance: 'تطبيق إلزامي لمبدأ عين الرقابة الثنائية (Four-Eyes Principle) الصارم لمنع النزاعات الأكاديمية.'
                        },
                        {
                            code: 'SOP-EXM-03',
                            system: 'exams',
                            systemName: 'الامتحانات والكنترول',
                            title: 'استخراج كشوف الدرجات الرسمية والتحقق بالباركود و HMAC-SHA256',
                            badge: 'مستندي مؤمن',
                            badgeColor: 'emerald',
                            role: 'المسجل العام / رئيس الكنترول المركزي',
                            targetSection: 'transcripts',
                            targetAction: 'loadTranscriptsView()',
                            targetLabel: 'الانتقال لمحرك كشوف الدرجات والشهادات ↗',
                            objective: 'طباعة كشوف الدرجات التراكمية الرسمية والمصدقات النهائية المؤمنة بعلامة مائية وباركود تحقق رقمي مشفر.',
                            hint: 'كود الباركود المطبوع يحتوي على توقيع رقمي HMAC؛ عند مسحه بالهاتف لا يظهر رابط عادي بل يفتح بوابة التحقق المركزية الرسمية التابعة للمعهد.',
                            warning: 'تحجب بوابة التحقق العامة البيانات الحساسة (الرقم الوطني وهاتف الطالب) وتكتفي بعرض الاسم والتقدير وصحة الوثيقة التزاماً بقوانين الخصوصية.',
                            visualFlow: [
                                { name: 'توليد الكشف', icon: '📄' },
                                { name: 'توقيع HMAC-SHA256', icon: '🔐' },
                                { name: 'العلامة المائية', icon: '💧' },
                                { name: 'الطباعة الآمنة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'قفل واعتماد درجات كافة المقررات للفصل أو العام الدراسي'
                            ],
                            steps: [
                                'الدخول لقسم (كشوف الدرجات والمصدقات).',
                                'تحديد الطالب أو استخراج كشف مجمع لكامل الشعبة أو الأوائل.',
                                'يقوم المحرك بتوليد الكشف المائي محتوياً على: المقررات، الساعات، الدرجات، التقديرات، والمعدل التراكمي العام.',
                                'يتم تضمين توقيع رقمي فريد HMAC-SHA256 ورمز QR في أسفل كل وثيقة.',
                                'إرسال المستند للطباعة المباشرة على الورق الرسمي المعتمد للمعهد.'
                            ],
                            outputs: ['كشف درجات رسمي مؤمن غير قابل للتزوير', 'رابط تحقق عام موثق'],
                            governance: 'لا تصدر أي مصدقة إلا برقم إشاري متسلسل مسجل في جدول سجلات المحررات الرسمية DocumentVerifications.'
                        },
                        {
                            code: 'SOP-ROL-01',
                            system: 'progression',
                            systemName: 'الترحيل والترقية السنوية',
                            title: 'الترحيل والترقية السنوية للأفواج والناجحين والراسبين',
                            badge: 'سنوي حرج',
                            badgeColor: 'purple',
                            role: 'المسجل العام / رئيس الكنترول المركزي / عميد المعهد',
                            targetSection: 'rollover',
                            targetAction: 'loadRolloverCenter()',
                            targetLabel: 'الانتقال لمركز الترحيل الأكاديمي ↗',
                            objective: 'ترقية الطلاب الناجحين للمستوى التالي، وتثبيت الراسبين، ونقل الخريجين لسجل الخريجين مع بدء العام الجديد.',
                            hint: 'الترحيل من شاشة «الترفيع السنوي وتجديد الانتساب» وحدها (SOP-RES-06)، بعد أن يفتح المدير العام وحدة النتائج والترفيع (SOP-RES-01). تبويب الترحيل القديم في «التقويم والسنة الدراسية» أُلغي لأنه كان يرفّع الطلاب دون الرجوع إلى نتائجهم المعتمدة.',
                            warning: 'إجراء الترحيل لا يتم إلا بعد قفل كافة الامتحانات واعتماد نتائج الدور الثاني بالكامل.',
                            visualFlow: [
                                { name: 'فحص نتائج العام', icon: '📊' },
                                { name: 'نسخ احتياطي إجباري', icon: '💾' },
                                { name: 'ترقية المستويات', icon: '🪜' },
                                { name: 'فتح العام الجديد', icon: '🎉' }
                            ],
                            prerequisites: [
                                'اعتماد كافة نتائج الامتحانات للدورين الأول والثاني وقفل المواد'
                            ],
                            steps: [
                                'افتح «الترفيع السنوي وتجديد الانتساب» واختر الفرع والعام الجديد.',
                                'راجع المعاينة وقائمة المحجوبين، ثم أنشئ الخطة.',
                                'خذ نسخة احتياطية حديثة، واكتب ملاحظات القرار، واضغط «بدء التنفيذ».',
                                'افتح تقرير المطابقة وتأكد من خلوه من الاختلافات. التفاصيل في SOP-RES-06.'
                            ],
                            outputs: ['قوائم الطلاب محدثة للعام الدراسي الجديد', 'سجل تاريخي كامل لحالة كل طالب'],
                            governance: 'يتم قفل العام الدراسي السابق لمنع أي تعديل لاحق على قيود الطلاب أو درجاتهم المحسومة.'
                        },
                        {
                            code: 'SOP-ROL-02',
                            system: 'progression',
                            systemName: 'الترحيل والترقية السنوية',
                            title: 'غلق العام الدراسي والأرشفة الأكاديمية التاريخية',
                            badge: 'سنوي إداري',
                            badgeColor: 'amber',
                            role: 'المسجل العام / مدير إدارة تقنية المعلومات',
                            targetSection: 'academic_years',
                            targetAction: '',
                            targetLabel: 'معاينة الأعوام الدراسية والأرشيف ↗',
                            objective: 'إنهاء العام الدراسي المنصرم بصورة رسمية، وحفظ كافة سجلاته في الأرشيف الدائم المقروء فقط.',
                            hint: 'الأرشيف الأكاديمي التاريخي يتيح لك استخراج سجلات أي دفعة سابقة من أي عام حتى بعد 20 عاماً مع الحفاظ على بصمتها الأصلية.',
                            warning: 'بمجرد وسم العام الدراسي بـ (مغلق ومؤرشف)، تصبح كافة سجلاته محمية من أي إضافة أو تعديل.',
                            visualFlow: [
                                { name: 'مطابقة السجلات', icon: '📑' },
                                { name: 'إعلان الخاتمة', icon: '🏁' },
                                { name: 'الأرشفة للقراءة فقط', icon: '🗄️' },
                                { name: 'تجميد التعديلات', icon: '🧊' }
                            ],
                            prerequisites: [
                                'اكتمال الترحيل السنوي للأفواج (SOP-ROL-01)'
                            ],
                            steps: [
                                'الانتقال لقسم (الأعوام الدراسية).',
                                'اختيار العام المنتهي والضغط على (إغلاق العام الدراسي نهائياً).',
                                'يقوم النظام بتحويل كافة القيود والسجلات إلى وضع (للقراءة فقط - Read-Only).',
                                'تفعيل العام الدراسي الجديد ليكون هو العام النشط لكافة الفروع.',
                                'توليد كتاب الإحصائية السنوية العامة لوزارة التعليم ومكتب المعاهد الدينية.'
                            ],
                            outputs: ['سنة أكاديمية مؤرشفة بصيغة غير قابلة للتعديل', 'تفعيل رسمي للسنة الدراسية الجديدة'],
                            governance: 'يمنع النظام إجراء أي عمليات قيد أو تعديل درجات في سنة سابقة دون قرار استثنائي من الوزارة.'
                        },
                        {
                            code: 'SOP-BRN-01',
                            system: 'branches',
                            systemName: 'الفروع والمقرات والعقارات',
                            title: 'قيد وإدارة فروع المعهد وتطبيق العزل الجغرافي الصارم (BranchScope)',
                            badge: 'سيادي مؤسسي',
                            badgeColor: 'indigo',
                            role: 'مدير عام الفروع / إدارة المقر العام (HQ)',
                            targetSection: 'branches',
                            targetAction: 'loadBranchesData()',
                            targetLabel: 'الانتقال لمركز إدارة الفروع والمقرات ↗',
                            objective: 'تسجيل فرع جديد للمعهد في أي مدينة ليبية، وضبط نطاق وصول موظفيه وفق العزل الجغرافي الصارم.',
                            hint: 'العزل الجغرافي (BranchScope) يعمل تلقائياً داخل قاعدة البيانات؛ فلا يستطيع موظف فرع بنغازي أو مصراتة رؤية أي طالب أو كشف يتبع فرع طرابلس حتى لو حاول التلاعب بالرابط.',
                            warning: 'فقط مستخدمو المقر العام (HQ Scope) هم الذين يحق لهم استعراض بيانات الفروع مجتمعة.',
                            visualFlow: [
                                { name: 'قيد الفرع والمدينة', icon: '📍' },
                                { name: 'تحديد كود الفرع', icon: '🏷️' },
                                { name: 'تطبيق BranchScope', icon: '🛡️' },
                                { name: 'تنسيب الموظفين', icon: '👔' }
                            ],
                            prerequisites: [
                                'قرار رسمي من وزارة التعليم أو إدارة المعهد بإنشاء الفرع'
                            ],
                            steps: [
                                'الدخول لقسم (إدارة الفروع والمقرات) من حساب المقر العام.',
                                'النقر على (➕ إضافة فرع تعليمي جديد).',
                                'تدوين: اسم الفرع (مثلاً: فرع مصراتة المركزي)، الكود (مثل 03)، المدينة، العنوان التفصيلي، وهاتف التواصل.',
                                'تحديد الطاقة الاستيعابية الإجمالية، والمبنى المعتمد.',
                                'حفظ وتفعيل الفرع؛ حيث يولد النظام تلقائياً نطاق العزل الجغرافي الخاص به.'
                            ],
                            outputs: ['فرع رسمي معتمد ومفعل على الخريطة الأكاديمية', 'نطاق بيانات معزول برمجياً'],
                            governance: 'حماية خصوصية الفروع وتطبيق صارم للعزل الميداني مع إبقاء الرقابة الكاملة للمقر العام.'
                        },
                        {
                            code: 'SOP-BRN-02',
                            system: 'branches',
                            systemName: 'الفروع والمقرات والعقارات',
                            title: 'عقود إيجار المقرات وجدولة الأقساط والامتثال المالي',
                            badge: 'مالي رقابي',
                            badgeColor: 'amber',
                            role: 'مدير الشؤون المالية والإدارية / الإدارة القانونية',
                            targetSection: 'branches_contracts',
                            targetAction: 'loadContractsData()',
                            targetLabel: 'الانتقال لمركز عقود الفروع والمقرات ↗',
                            objective: 'إدارة عقود إيجار مقرات الفروع المستأجرة، متابعة مدد التجديد، وجدولة دفعات الإيجار والتنبيه باستحقاقها.',
                            hint: 'يرسل النظام تنبيهاً ذكياً باللون الأصفر قبل شهر من انتهاء عقد إيجار أي مقر لتفادي أي إشكاليات قانونية مع الملاك.',
                            warning: 'تسجيل أي قسط إيجار مسدد يتطلب إرفاق سند الصرف أو الشيك المصرفي لضمان التدقيق المالي.',
                            visualFlow: [
                                { name: 'تسجيل بيانات المقر', icon: '🏢' },
                                { name: 'بنود العقد والمدة', icon: '📜' },
                                { name: 'جدولة الأقساط', icon: '📅' },
                                { name: 'تنبيهات الاستحقاق', icon: '🔔' }
                            ],
                            prerequisites: [
                                'نسخة معتمدة من عقد إيجار أو ملكية المقر'
                            ],
                            steps: [
                                'الدخول لقسم (عقود الفروع والممتلكات).',
                                'اختيار الفرع والمقر محل العقد، وإدخال بيانات المالك والحساب المصرفي.',
                                'تحديد قيمة الإيجار السنوي/الشهري، تاريخ بداية ونهاية العقد، وشروط التجديد.',
                                'توليد جدول الأقساط الدورية التلقائي.',
                                'متابعة حالة السداد: [مسدد]، [مستحق قريباً]، [متأخر].',
                                'طباعة كشف العقود بزر (طباعة الكشف): ورقة عرضية بترويسة المعهد، وتُطبع العقود الظاهرة حسب البحث والتصفية.'
                            ],
                            outputs: ['عقد مسجل ومرقم في السجل الاستثماري', 'جدول تدفقات نقدية لإيجارات الفروع'],
                            governance: 'تخضع العقود للمطابقة المالية اللائحية لتفادي أي غرامات تأخير أو إخلاء غير متوقع للمقرات.'
                        },
                        {
                            code: 'SOP-BRN-03',
                            system: 'branches',
                            systemName: 'الفروع والمقرات والعقارات',
                            title: 'تقييم جاهزية الفروع والمتابعة الميدانية ومعايير الجودة',
                            badge: 'جودة وتفتيش',
                            badgeColor: 'teal',
                            role: 'لجنة التفتيش الميداني والجودة الأكاديمية',
                            targetSection: 'branch_assessments',
                            targetAction: 'loadAssessmentsData()',
                            targetLabel: 'الانتقال لشاشة تقييم الفروع والجودة ↗',
                            objective: 'تقييم الجاهزية التشغيلية للفروع (القاعات، المعامل، السلامة، توفر الكتب، كفاءة التدريس) ومنح درجة امتثال.',
                            hint: 'يتم احتساب مؤشر الامتثال العام للفرع كنسبة مئوية تظهر بجانب اسم الفرع في لوحة تحكم المدير العام.',
                            warning: 'أي فرع يحصل على تقييم أقل من 60% يوضع تلقائياً في قائمة (الفروع تحت الملاحظة الإدارية المكثفة).',
                            visualFlow: [
                                { name: 'الزيارة الميدانية', icon: '🚗' },
                                { name: 'معايير التقييم', icon: '📊' },
                                { name: 'حساب الامتثال', icon: '📈' },
                                { name: 'تقرير التوصيات', icon: '📝' }
                            ],
                            prerequisites: [
                                'نموذج التفتيش الميداني المعتمد من المعهد'
                            ],
                            steps: [
                                'الدخول لقسم (تقييمات الفروع والجودة).',
                                'اختيار الفرع وتاريخ الزيارة التفتيشية.',
                                'رصد درجات بنود التقييم: (البنية التحتية، الانضباط الأكاديمي، كفاءة التسجيل، النظافة والسلامة).',
                                'تدوين الملاحظات الحرجة والتوصيات التصحيحية.',
                                'اعتماد التقييم وإرسال نسخة تلقائية لمدير الفرع مع مهلة زمنية لمعالجة القصور.'
                            ],
                            outputs: ['تقرير تقييم جاهزية الفرع', 'مؤشر أداء الجودة العام (Branch Compliance Score)'],
                            governance: 'تقارير الجودة ترفع مباشرة للمقر العام لضمان اتخاذ قرارات الدعم أو المساءلة بناء على مؤشرات دقيقة.'
                        },
                        {
                            code: 'SOP-BRN-04',
                            system: 'branches',
                            systemName: 'الفروع والمقرات والعقارات',
                            title: 'إرسال طلب صيانة أو احتياج للفرع',
                            badge: 'عند الطلب',
                            badgeColor: 'blue',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع',
                            targetSection: 'branch_requests',
                            targetAction: 'loadBranchOperations()',
                            targetLabel: 'فتح طلبات الصيانة ↗',
                            objective: 'إبلاغ الإدارة العامة بأعطال الفرع واحتياجاته ومتابعة حالة كل طلب.',
                            hint: 'يرى الفرع طلباته وحدها، ويُسجَّل الطلب باسم فرع صاحب الحساب دائماً.',
                            warning: 'تغيير حالة الطلب للإدارة العامة فقط.',
                            visualFlow: [
                                { name: 'كتابة الطلب', icon: '1️⃣' },
                                { name: 'الإرسال', icon: '2️⃣' },
                                { name: 'المتابعة', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية branches.requests أو branches.view'
                            ],
                            steps: [
                                'افتح «طلبات الصيانة» من القائمة الجانبية.',
                                'اضغط «فتح تذكرة جديدة» واختر التصنيف والأولوية، واكتب العنوان والتفاصيل.',
                                'أرسل الطلب، ثم تابع حالته من الشاشة نفسها.'
                            ],
                            outputs: ['طلب برقم تذكرة لدى الإدارة العامة'],
                            governance: 'إنشاء الطلب وكل تغيير في حالته محفوظ في سجل متابعة الطلب.'
                        },
                        {
                            code: 'SOP-BRN-05',
                            system: 'branches',
                            systemName: 'الفروع والمقرات والعقارات',
                            title: 'تسجيل مرافق الفرع',
                            badge: 'عند التغيير',
                            badgeColor: 'blue',
                            role: 'الإدارة العامة',
                            targetSection: 'branches_directory',
                            targetAction: 'loadBranchOperations()',
                            targetLabel: 'فتح دليل الفروع ↗',
                            objective: 'معرفة ما في كل فرع من قاعات ومكاتب ومرافق وحالة كل منها.',
                            hint: 'المرفق الذي ليس في القائمة يُضاف بزر «إضافة مرفق آخر».',
                            warning: 'ما يُترك عدده فارغاً يُزال من سجل الفرع عند الحفظ.',
                            visualFlow: [
                                { name: 'ملف الفرع', icon: '1️⃣' },
                                { name: 'المرافق', icon: '2️⃣' },
                                { name: 'الحفظ', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية branches.manage'
                            ],
                            steps: [
                                'افتح «دليل الفروع» ثم ملف الفرع، واختر «المرافق والتجهيزات».',
                                'اضغط «تعديل المرافق» واكتب العدد واختر الحالة لكل مرفق موجود.',
                                'اضغط «حفظ».'
                            ],
                            outputs: ['سجل مرافق الفرع بحالته الحالية'],
                            governance: 'كل حفظ مسجل باسم من نفذه، مع القائمة قبل التعديل وبعده.'
                        },
                        {
                            code: 'SOP-STU-05',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تقديم طلب استثناء رسمي واعتماده (شرط العمر والتسجيل في صف مقيّد)',
                            badge: 'اعتماد رسمي',
                            badgeColor: 'amber',
                            role: 'مسجل الفرع (تقديم) / مدير المعهد (قرار استثناء العمر) / الإدارة العامة (قرار الصف المقيّد)',
                            targetSection: 'student_workflow',
                            targetAction: 'openOfficialExceptionsTab()',
                            targetLabel: 'الانتقال لطلبات الاستثناء والاعتماد الرسمي ↗',
                            objective: 'تحويل حالة لا تنطبق عليها شروط القبول العادية إلى قرار رسمي موثق برقم فريد، بحيث لا يُنشأ أي قيد قبل صدور القرار بالاعتماد.',
                            hint: 'الطلب يُقدَّم بالهوية نفسها التي سيُقيَّد بها الطالب. بعد الاعتماد يُطبَّق تلقائياً عند تسجيل الطالب بتلك الهوية، ولا يُستخدم إلا مرة واحدة.',
                            warning: 'استثناء شرط العمر لا يتجاوزه إلا مدير المعهد. صلاحية الاعتماد العامة وحدها لا تكفي، وأي محاولة من غيره تُرفض من الخادم.',
                            visualFlow: [
                                { name: 'تقديم الطلب', icon: '📝' },
                                { name: 'مراجعة الإدارة', icon: '🔍' },
                                { name: 'القرار برقم فريد', icon: '🏛️' },
                                { name: 'تسجيل الطالب', icon: '✅' }
                            ],
                            prerequisites: [
                                'هوية الطالب كاملة (الرقم الوطني أو الإداري أو رقم الجواز)',
                                'مبررات مكتوبة لا تقل عن 10 أحرف'
                            ],
                            steps: [
                                'من مركز سير عمل الطلاب، افتح تبويب (طلبات الاستثناء والاعتماد الرسمي).',
                                'اختر نوع الطلب: استثناء شرط العمر، أو التسجيل في صف مقيّد (السنة الثانية فما فوق) مع تحديد المرحلة.',
                                'أدخل اسم الطالب والهوية، واكتب المبررات، ثم أرسل الطلب إلى الإدارة العامة. الرقم الوطني 12 رقماً بالضبط، والطلب برقم ناقص أو زائد يُرفض (منذ 2.23.1).',
                                'يتابع الفرع حالة الطلب من سجل الطلبات، ويبحث فيه برقم الطلب أو الاسم أو الهوية أو رقم القيد، ويختار «معتمد» ليرى المقبولين بالاعتماد.',
                                'بعد الاعتماد سجّل الطالب بالهوية نفسها المكتوبة في الطلب. يُطبَّق الاعتماد تلقائياً دون كتابة رقم الطلب، ويُستهلك مرة واحدة فقط.',
                                'الطلب المرفوع من استمارة التسجيل نفسها: عند اعتماده يصدر رقم القيد مباشرة ويظهر تحت اسم الطالب في السجل.',
                                'طلاب السنتين الثانية والثالثة والطلاب المنقولون برقم قيد سابق معفون من شرط العمر، فلا يلزمهم طلب استثناء عند تصحيح تاريخ الميلاد (منذ 2.23.9).',
                                'تصحيح تاريخ ميلاد طالب معتمد: من ملف الطالب عدّل التاريخ واكتب السبب، فيُرفع طلب تعديل بيانات إلى الإدارة العامة.'
                            ],
                            outputs: ['قرار إداري برقم بصيغة AD-YYYY-NNNNNN', 'قيد طالب مرتبط بقرار معتمد'],
                            governance: 'القرار نهائي ولا يُعدَّل، ويُسجَّل في سجل التدقيق مع صاحب القرار. الطلب الواحد لا يُبت فيه مرتين.'
                        },
                        {
                            code: 'SOP-STU-06',
                            system: 'settings',
                            systemName: 'الإعدادات والهيكل الإداري',
                            title: 'إدارة قواعد القبول بحسب العمر من الإعدادات المركزية',
                            badge: 'إعداد مركزي',
                            badgeColor: 'sky',
                            role: 'مدير عام النظام (Super Admin) / مدير المعهد',
                            targetSection: 'admin_settings',
                            targetAction: 'openAdmissionRulesSettings()',
                            targetLabel: 'الانتقال لقواعد القبول بحسب العمر ↗',
                            objective: 'ضبط حدود العمر لكل صفة قيد (نظامي أو انتساب) وجنس ونطاق مدينة، بحيث يطبّقها الخادم والواجهة معاً.',
                            hint: 'كل قاعدة تطابق صفة القيد والجنس ونطاق المدينة. الطالب الذي لا تطابقه قاعدة لا يُقبل، ولا يُفترض حد افتراضي.',
                            warning: 'تعديل القواعد يسري على كل تسجيل لاحق فقط، ولا يغيّر القيود القائمة. الحفظ يُسجَّل في سجل التدقيق.',
                            visualFlow: [
                                { name: 'تحديد القاعدة', icon: '🎓' },
                                { name: 'الحد الأدنى والأعلى', icon: '📏' },
                                { name: 'حفظ مركزي', icon: '💾' }
                            ],
                            prerequisites: [
                                'قرار معتمد بحدود العمر وصفات القيد'
                            ],
                            steps: [
                                'من الإعدادات الإدارية المركزية، افتح تبويب (قواعد القبول بحسب العمر).',
                                'أضف قاعدة أو عدّل قاعدة قائمة: الوصف، صفة القيد، الجنس، نطاق المدينة، الحد الأدنى، والحد الأعلى (فارغ = بلا حد).',
                                'حدّد المدن التي يتوفر فيها معهد نظامي للبنات، واحدة في كل سطر.',
                                'اضغط (حفظ القواعد مركزياً). يرفض النظام القاعدة المكررة أو الحد الأعلى الأقل من الأدنى.'
                            ],
                            outputs: ['قواعد قبول معتمدة مركزياً', 'أثر تلقائي على التسجيل والاستيراد'],
                            governance: 'تعديل القواعد من صلاحية الإعدادات المركزية فقط، وكل حفظ يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-07',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'طباعة السجل العام الرسمي مع التوقيعات المعتمدة',
                            badge: 'طباعة رسمية',
                            badgeColor: 'emerald',
                            role: 'مسجل شؤون الطلبة / الإدارة العامة',
                            targetSection: 'students',
                            targetAction: 'openOfficialRegistryPrint()',
                            targetLabel: 'الانتقال إلى سجل الطلاب وفتح الطباعة الرسمية ↗',
                            objective: 'إصدار كشف رسمي للطلاب المطابقين للفلاتر المعروضة، موقَّع من الموظفين المعتمدين في إعدادات التوقيعات المركزية.',
                            hint: 'طبّق الفلاتر المطلوبة في سجل الطلاب أولاً. الكشف يعرض حتى 500 طالب، ولكل سجل أكبر يُستخدم التصدير CSV.',
                            warning: 'الأسماء والمسميات في الكشف تُقرأ من الإعدادات المركزية، ولا تُكتب يدوياً. إخفاء الاسم في التسكين يُبقي المسمى الوظيفي.',
                            visualFlow: [
                                { name: 'تطبيق الفلاتر', icon: '🔎' },
                                { name: 'معاينة الكشف', icon: '👁️' },
                                { name: 'توقيع الموظفين', icon: '✍️' },
                                { name: 'الطباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'تسكين الموظفين المعتمدين في إعدادات التوقيعات'
                            ],
                            steps: [
                                'من قسم سجل الطلاب، طبّق الفلاتر المطلوبة (الفرع، العام الدراسي، الحالة).',
                                'اضغط (الطباعة الرسمية للسجل) لمعاينة الكشف.',
                                'راجع العنوان والعام الدراسي، واكتب اسم مستخرج الكشف إن لزم.',
                                'اضغط (طباعة الكشف الرسمي الآن) وسيظهر الكشف بصفات الموقّعين وأسمائهم دون أسطر توقيع منقّطة.'
                            ],
                            outputs: ['كشف رسمي للسجل العام مع التوقيعات المعتمدة'],
                            governance: 'كل طباعة رسمية تُسجَّل في سجل التدقيق بعدد السجلات المطبوعة. الكشف الموقَّع يُعدّ وثيقة رسمية.'
                        },
                        {
                            code: 'SOP-STU-08',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تسجيل الطالب غير الليبي ورفع ملفه للاعتماد المركزي',
                            badge: 'غير ليبي',
                            badgeColor: 'emerald',
                            role: 'مسجل شؤون الطلبة بالفرع',
                            targetSection: 'students',
                            targetAction: 'openAddStudentModal()',
                            targetLabel: 'فتح نموذج تسجيل الطالب ↗',
                            objective: 'قيد الطالب غير الليبي كمسودة، ثم رفع ملفه كاملاً للإدارة العامة للاعتماد دون رقم قيد مسبق.',
                            hint: 'اختر تصنيف الجنسية (غير ليبي)، ثم اختر الجنسية من القائمة المعتمدة، وأدخل رقم الجواز.',
                            warning: 'لا يُصدر رقم القيد إلا بعد اعتماد الإدارة العامة. الملف الناقص لا يُرفع للاعتماد.',
                            visualFlow: [
                                { name: 'إدخال البيانات', icon: '📝' },
                                { name: 'رفع المستندات', icon: '📎' },
                                { name: 'رفع للاعتماد', icon: '📨' }
                            ],
                            prerequisites: [
                                'جواز السفر وصورته الملونة',
                                'شهادة ميلاد لغير الليبيين',
                                'الشهادة الإعدادية أو معادلتها',
                                'إقامة سارية والشهادة الصحية'
                            ],
                            steps: [
                                'في نموذج التسجيل، اختر تصنيف الجنسية (غير ليبي) ثم الجنسية من القائمة.',
                                'أدخل بيانات الطالب ورقم الجواز، ثم احفظ: يُحفظ الطالب كمسودة دون رقم قيد.',
                                'ارفع المستندات الإلزامية كلها من ملف الطالب.',
                                'اضغط (حفظ الطالب ورفع طلب التسجيل للإدارة العامة). إن نقص مستند يعرض النظام اسمه.'
                            ],
                            outputs: ['ملف مرفوع للإدارة العامة بانتظار القرار'],
                            governance: 'الرفع يُسجَّل في سجل التدقيق. الإدارة العامة وحدها تعتمد الملف أو ترفضه.'
                        },
                        {
                            code: 'SOP-STU-10',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'معالجة رسائل «تم حظر الملف» و«تعذر الاتصال بالخادم» عند الرفع',
                            badge: 'استكشاف الأخطاء',
                            badgeColor: 'amber',
                            role: 'مسجل شؤون الطلبة بالفرع',
                            targetSection: 'students',
                            targetAction: '',
                            targetLabel: '',
                            objective: 'التعرف على السبب الفعلي لفشل الرفع أو الحفظ ومعالجته دون تكرار المحاولة عشوائياً.',
                            hint: 'تعرض الرسالة الآن سبب الفشل ورمز HTTP بين قوسين، مثل [HTTP 413] أو [HTTP 419].',
                            warning: 'لا ترفع ملفات من مصدر غير موثوق. الحظر الصحيح يعني أن الملف يحوي شيفرة مضمنة.',
                            visualFlow: [
                                { name: 'قراءة الرسالة', icon: '👁️' },
                                { name: 'تحديد السبب', icon: '🔎' },
                                { name: 'المعالجة', icon: '🛠️' }
                            ],
                            prerequisites: ['الملف الأصلي بصيغة PDF أو JPG أو PNG أو WebP بحجم أقل من 10 ميغابايت'],
                            steps: [
                                'إن ظهر 413: صغّر حجم الصور أو ارفع الملفات على دفعات.',
                                'إن ظهر 419: حدّث الصفحة بـ Ctrl+F5 وأعد المحاولة.',
                                'إن ظهر 502 أو 504: الخادم يُعاد تشغيله أو مشغول، انتظر دقيقة وأعد المحاولة.',
                                'إن تكرر حظر ملف سليم: أعد حفظه من برنامج عرض الصور أو اطبعه PDF جديداً ثم ارفعه، وإلا بلّغ الدعم مع سجل المتصفح المرفق.'
                            ],
                            outputs: ['سبب فشل محدد وإجراء معالجة'],
                            governance: 'محاولات رفع الملفات المشبوهة تُسجَّل في سجل الخادم بتحذير فحص الفيروسات.'
                        },
                        {
                            code: 'SOP-STU-12',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'إخراج تعريف طالب أو شهادة حسن السيرة والسلوك',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'من يملك صلاحية طباعة الوثائق الرسمية',
                            targetSection: 'students',
                            targetAction: '',
                            targetLabel: 'فتح سجل الطلاب ↗',
                            objective: 'إخراج الوثيقة للطالب المقيد برقم تسلسلي محفوظ في أرشيف الوثائق.',
                            hint: 'إن كانت للطالب وثيقة سارية لهذا العام تُعرض هي ولا يصدر رقم جديد.',
                            warning: 'إعادة طباعة وثيقة سبق طباعتها تتطلب كتابة السبب. لا تصدر الوثيقة قبل تعريف الموقّعين.',
                            visualFlow: [
                                { name: 'اختيار الطالب', icon: '👤' },
                                { name: 'إصدار', icon: '📄' },
                                { name: 'طباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'الطالب مقيد قيداً نشطاً في العام الحالي',
                                'الموقّعون معرَّفون في «الإعدادات الإدارية»، تبويب الموقّعين',
                                'لا توجد في سجل الطالب مخالفة جسيمة عند طلب حسن السيرة'
                            ],
                            steps: [
                                'من سجل الطلاب أو ملف الطالب اضغط «تعريف طالب» أو «حسن سلوك».',
                                'تظهر نافذة فيها رقم الوثيقة. اضغط «فتح الوثيقة للطباعة».',
                                'إن طُبعت الوثيقة من قبل، اكتب سبب إعادة الطباعة ثم افتحها.',
                                'إن ظهرت رسالة عن موقّع غير معرَّف، عرّفه من تبويب الموقّعين ثم أعد المحاولة.'
                            ],
                            outputs: ['وثيقة برقم تسلسلي ورمز تحقق، محفوظة في أرشيف الوثائق'],
                            governance: 'كل إصدار وكل طباعة يُسجَّلان في سجل التدقيق. يمكن إطفاء «إظهار الاسم» لخانة الموقّع فتُطبع الصفة وحدها.'
                        },
                        {
                            code: 'SOP-STU-11',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تقديم طلب طالب والبت فيه (إيقاف أو تجديد قيد، تغيير صفة، نقل)',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'مدير الفرع للتقديم، والإدارة العامة للقرار',
                            targetSection: 'student_workflow',
                            targetAction: '',
                            targetLabel: 'فتح طلبات الطلاب ↗',
                            objective: 'رفع طلب الطالب من الفرع ثم صدور القرار فيه من الإدارة العامة.',
                            hint: 'تجديد القيد للطالب الموقوف قيده فقط. لا يُقبل طلب ثانٍ للطالب والأول قيد المراجعة.',
                            warning: 'القرار نهائي ولا يُعاد البت في الطلب بعده. سبب الرفض أو الإعادة إلزامي.',
                            visualFlow: [
                                { name: 'طلب من الفرع', icon: '📝' },
                                { name: 'مراجعة', icon: '🔎' },
                                { name: 'قرار', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية «تقديم طلبات الطلاب» لمن يرفع الطلب',
                                'مرفق بصيغة PDF أو JPG أو PNG أو WebP عند الحاجة'
                            ],
                            steps: [
                                'اضغط زر رفع الطلب، واختر الطالب ونوع الطلب، واكتب السبب وأرفق المستند.',
                                'تفتح الإدارة العامة الطلب من القائمة، وتطّلع على المرفق من «عرض المرفق».',
                                'تختار اعتماد أو رفض أو إعادة للفرع، وتكتب السبب عند الرفض أو الإعادة.',
                                'يظهر القرار وملاحظته تحت الطلب في تبويب المكتملة.'
                            ],
                            outputs: ['قرار مرقّم، وتحديث حالة الطالب عند الاعتماد فقط'],
                            governance: 'المرفقات تُحفظ في الخزنة المشفرة، وكل قرار يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-27',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'نقل طالب إلى فرع آخر أثناء العام الدراسي',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'الفرعان والإدارة العامة',
                            targetSection: 'student_workflow',
                            targetAction: '',
                            targetLabel: 'فتح طلبات الطلاب ↗',
                            objective: 'نقل الطالب وقيد عامه إلى الفرع الجديد مع بقاء درجاته المرصودة محسوبة له.',
                            hint: 'ينتقل قيد العام الحالي مع الطالب عند الاعتماد النهائي. الدرجة المرصودة في الفرع القديم تبقى في كشفه وتُحسب للطالب، ولا يطلبها كشف الفرع الجديد. قيود الأعوام السابقة تبقى في فرعها (منذ 2.23.3).',
                            warning: 'لا يُنقل الطالب بعد اعتماد نتيجته لهذا العام إلا بعد ترحيل قيده إلى العام الجديد. وإن كان كشف الفرع الجديد معتمداً فلا يدخله الطالب إلا بعد أن تعيده الإدارة العامة إلى الفرع (منذ 2.23.10). طلب النقل الذي بدأ قبل العام الجديد لا يُعتمد نهائياً قبل ترحيل قيد الطالب (منذ 2.24.0).',
                            visualFlow: [
                                { name: 'طلب النقل', icon: '📝' },
                                { name: 'قبول الفرع الجديد', icon: '🤝' },
                                { name: 'اعتماد الإدارة', icon: '✅' },
                                { name: 'مزامنة الكشوف', icon: '🔄' }
                            ],
                            prerequisites: [
                                'نتيجة الطالب لهذا العام غير معتمدة بعد'
                            ],
                            steps: [
                                'يرفع الفرع الحالي طلب النقل مع السبب، وتدرسه الإدارة العامة، ثم يقبله الفرع الجديد، ثم تعتمده الإدارة العامة نهائياً.',
                                'يفتح الفرع القديم كشوفه غير المعتمدة فتتحدث قائمة الطلبة (أو بزر «تحديث قائمة الطلاب»)، فيخرج الطالب من الكشوف التي لم تُرصد له فيها درجة، ويبقى في الكشوف التي رُصدت له فيها.',
                                'يكمل الفرع القديم اعتماد الكشوف التي فيها درجات الطالب، لأن الدرجة لا تُحسب قبل اعتماد كشفها.',
                                'يفتح الفرع الجديد كشوفه غير المعتمدة فينضم الطالب إليها، أو يفتح الطالب في «الرصد بالطالب» ويضيف مقرراته الناقصة، ثم يرصد درجاته.',
                                'يصدر الفرع الجديد رقم جلوس للطالب من شاشة أرقام الجلوس. رقمه القديم ملغى ولا يُعطى لغيره.'
                            ],
                            outputs: ['قرار نقل مرقّم يظهر للفرعين', 'قيد العام في الفرع الجديد'],
                            governance: 'تغيير فرع القيد وإلغاء رقم الجلوس القديم مسجّلان في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-28',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تسجيل انقطاع طالب عن الدراسة أو عودته',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'الفرع يرفع الطلب، والإدارة العامة تنفّذ أو تعتمد',
                            targetSection: 'students',
                            targetAction: '',
                            targetLabel: 'فتح سجل الطلاب ↗',
                            objective: 'تغيير حالة الطالب إلى «منقطع» من ملفه مع كتابة سبب الانقطاع، وحفظ السبب في بياناته وسجله.',
                            hint: 'يتغير قيد الطالب في العام الحالي مع حالته، فلا يُحسب بين المقيدين ولا يدخل الكشوف الجديدة ولا الترفيع. والتغيير من شاشة «الحالة السنوية» يغيّر حالة الطالب في ملفه أيضاً (منذ 2.44.0).',
                            warning: 'لا يُقبل التغيير إن كانت للطالب نتيجة محتسبة لهذا العام، أو اعتُمدت نتائج فرعه، أو كان له طلب تغيير قيد مفتوح؛ وتذكر الرسالة السبب.',
                            visualFlow: [
                                { name: 'ملف الطالب', icon: '👤' },
                                { name: 'الحالة والسبب', icon: '📝' },
                                { name: 'حفظ أو رفع طلب', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية تغيير حالة الطالب',
                                'الطالب مقيد أو موقوف القيد'
                            ],
                            steps: [
                                'افتح ملف الطالب ثم تبويب «الإجراءات المباشرة».',
                                'في «تغيير حالة الطالب» اختر «منقطع»، واكتب سبب الانقطاع في خانة «ملاحظات عند الانقطاع».',
                                'اضغط «تطبيق تغيير الحالة». من الإدارة العامة تتغير الحالة فوراً ويصدر قرار برقم، ومن الفرع يُرفع طلب إلى الإدارة العامة وتتغير الحالة عند اعتماده.',
                                'يظهر السبب والتاريخ في «البيانات الشخصية» تحت بيانات القيد، وفي «السجل الموحد».',
                                'إن عاد الطالب تختار الإدارة العامة «مقيد نشط» وتكتب السبب، ويبقى الانقطاع السابق في السجل.'
                            ],
                            outputs: ['حالة الطالب «منقطع» مع السبب والتاريخ', 'قرار مرقّم'],
                            governance: 'كل تغيير يُسجَّل في سجل التدقيق بالحالة القديمة والجديدة والسبب واسم من أجراه.'
                        },
                        {
                            code: 'SOP-STU-09',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'اعتماد أو رفض ملف تسجيل الطالب (ليبي وغير ليبي)',
                            badge: 'اعتماد مركزي',
                            badgeColor: 'amber',
                            role: 'الإدارة العامة (شؤون الطلبة / المدير العام)',
                            targetSection: 'student_workflow',
                            targetAction: 'openNonLibyanReviewTab()',
                            targetLabel: 'فتح مراجعة تسجيل الطلاب ↗',
                            objective: 'مراجعة مستندات الطالب، ثم اعتماده فيصدر رقم القيد، أو رفضه: الليبي يعود ملفه للفرع للتصحيح، وغير الليبي يُحذف ملفه نهائياً.',
                            hint: 'عاين كل مستند من روابط المعاينة قبل القرار.',
                            warning: 'رفض ملف غير الليبي يحذف بياناته ومستنداته نهائياً ولا رجعة فيه، أما الليبي فيُعاد للفرع. السبب إلزامي.',
                            visualFlow: [
                                { name: 'معاينة المستندات', icon: '🔎' },
                                { name: 'اعتماد', icon: '✅' },
                                { name: 'أو رفض وحذف', icon: '🗑️' }
                            ],
                            prerequisites: [
                                'ملف مرفوع من الفرع بمستنداته الكاملة'
                            ],
                            steps: [
                                'افتح تبويب (تسجيل الطلاب للاعتماد). يطابق العدد على التبويب مؤشر الإحصائيات.',
                                'عاين كل مستند من رابط (معاينة) المجاور له. تظهر نسبة التحميل؛ وإن انقطع الاتصال أعد المحاولة.',
                                'للاعتماد: اضغط (اعتماد وتوليد رقم القيد)، فيصدر الرقم ويصل إشعار للفرع.',
                                'للرفض: اكتب السبب ثم اضغط (رفض وإعادة الملف للفرع) للليبي، أو (رفض وحذف الملف نهائياً) لغير الليبي.'
                            ],
                            outputs: ['رقم قيد رسمي عند الاعتماد', 'حذف نهائي للملف عند الرفض'],
                            governance: 'كل قرار يُسجَّل في سجل التدقيق. سجل الرفض يحفظ المرجع وسببه فقط دون البيانات الشخصية.'
                        },
                        {
                            code: 'SOP-SET-05',
                            system: 'settings',
                            systemName: 'الإعدادات والهيكل الإداري',
                            title: 'إدارة الجنسيات المعتمدة للتسجيل',
                            badge: 'إعداد مركزي',
                            badgeColor: 'sky',
                            role: 'مدير عام النظام (Super Admin) / مدير المعهد',
                            targetSection: 'admin_settings',
                            targetAction: 'openNationalitiesSettings()',
                            targetLabel: 'الانتقال إلى الجنسيات المعتمدة للتسجيل ↗',
                            objective: 'ضبط قائمة الجنسيات التي يختار منها مسجل الفرع عند تسجيل الطالب غير الليبي.',
                            hint: 'الجنسية الموقوفة لا تظهر للتسجيل الجديد، ويحتفظ بها الطلاب المسجلون بها.',
                            warning: 'الجنسية «ليبي» ثابتة للطالب الليبي ولا تُضاف إلى هذه القائمة.',
                            visualFlow: [
                                { name: 'إضافة جنسية', icon: '➕' },
                                { name: 'إيقاف عند الحاجة', icon: '⏸️' }
                            ],
                            prerequisites: [
                                'قرار معتمد بإضافة الجنسية أو إيقافها'
                            ],
                            steps: [
                                'من الإعدادات الإدارية المركزية، افتح تبويب (الجنسيات المعتمدة للتسجيل).',
                                'اكتب اسم الجنسية واضغط (إضافة الجنسية).',
                                'لإيقاف جنسية اضغط (إيقاف) بجانبها، ولا تُحذف الجنسية نهائياً.'
                            ],
                            outputs: ['قائمة جنسيات معتمدة تظهر في نموذج التسجيل'],
                            governance: 'كل إضافة وتعديل وإيقاف يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-SET-04',
                            system: 'settings',
                            systemName: 'الإعدادات والهيكل الإداري',
                            title: 'حفظ مسميات التوقيعات الرسمية وربطها بالموظفين المعتمدين',
                            badge: 'توقيع رسمي',
                            badgeColor: 'sky',
                            role: 'مدير عام النظام (Super Admin) / مدير المعهد',
                            targetSection: 'admin_settings',
                            targetAction: 'openSignatoriesSettings()',
                            targetLabel: 'الانتقال لمسميات التوقيعات والاعتمادات ↗',
                            objective: 'تحديد الصفة الوظيفية والموظف الذي يظهر اسمه في كل مستند رسمي (الشهادات، كشف الحضور، إنذار الغياب، التقرير السري، السجل الرسمي، كشف الدرجات).',
                            hint: 'إذا كان الموظف مسكّناً بإخفاء الاسم، تظهر الصفة الوظيفية فقط في المستند. خانة «مدير المعهد (الفرع)» تطبع اسم المدير المسكّن في الفرع، فإن لم يوجد طبعت «اسم المدير» المكتوب في بيانات الفرع. احفظ بعد كل تعديل، ثم اطبع معاينة للتحقق. بطاقة «نواقص الإصدار» في شاشة الوثائق الرسمية تذكر كل خانة توقيع مطلوبة بلا اسم أو مسمى أو غير مفعّلة، لكل فرع. بطاقات الفصل الدراسي الأول والفترتين لها خانة واحدة باسمها «بطاقة الفصل الدراسي الأول وبطاقتا الفترتين الأولى والثانية»، ولا تأخذ توقيع «استمارة نجاح سنوات النقل».',
                            warning: 'المستندات الرسمية تقرأ المسميات من هذه الإعدادات مباشرة، فأي خطأ هنا يظهر في كل مستند يُطبع بعد الحفظ.',
                            visualFlow: [
                                { name: 'اختيار الصفة', icon: '🧩' },
                                { name: 'ربط الموظف', icon: '👤' },
                                { name: 'حفظ مركزي', icon: '💾' },
                                { name: 'التحقق بالمعاينة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'تسكين الموظف في الصفة الوظيفية المعتمدة من الهيكل التنظيمي'
                            ],
                            steps: [
                                'من الإعدادات الإدارية المركزية، افتح تبويب (مسميات التوقيعات والاعتمادات).',
                                'لكل خانة توقيع، حدّد الصفة الوظيفية المسؤولة أو اكتب مسمى مخصصاً، وعدّل وصف الخانة عند الحاجة.',
                                'لكل خانة، حدّد إظهار الصفة وإظهار الاسم في المستند بشكل مستقل. الخانة التي لا تُحدَّد فيها صفة لا تطبع أي اسم أو صفة، ولا يضع النظام نصاً ثابتاً مكانها.',
                                'لإيقاف خانة بتوقيعها من مستند معيّن أطفئ مفتاح (الخانة مفعّلة). المستند يُطبع بعدها دون تلك الخانة.',
                                'اضغط (حفظ وتطبيق كافة التوقيعات). لا يُحفظ شيء إن لم تتغير القيم.',
                                'اطبع معاينة لأحد المستندات للتحقق من الأسماء والمسميات.'
                            ],
                            outputs: ['مسميات توقيع معتمدة مركزياً', 'أثر فوري على كل المستندات الرسمية'],
                            governance: 'تعديل التوقيعات من صلاحية الإعدادات المركزية فقط، وكل حفظ يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-MON-02',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات وصحة الخادم',
                            title: 'متابعة البلاغات والطلبات المفتوحة والتحديث التلقائي للقوائم',
                            badge: 'متابعة دورية',
                            badgeColor: 'indigo',
                            role: 'مدير عام النظام (Super Admin) / مسؤول الدعم الفني / موظف الإدارة العامة المكلف',
                            targetSection: 'bug-reports',
                            targetAction: '',
                            targetLabel: 'الانتقال إلى بلاغات الأخطاء ↗',
                            objective: 'متابعة البلاغات الجديدة وطلبات الاعتماد المعلقة دون إعادة فتح الشاشة يدوياً، لأن القوائم المفتوحة تتحدث وحدها كل 30 ثانية.',
                            hint: 'إذا لم يظهر سجل جديد بعد مدة، اضغط تحديث في الشاشة نفسها. إذا تكرر ظهور رسالة فشل الاتصال، أبلغ الدعم الفني، فالمشكلة في الخادم وليست في الشاشة. دليل الإجراءات وبرنامج لوحة التحكم يحمّلهما المتصفح مرة واحدة ويتجددان وحدهما بعد كل تحديث (منذ 2.23.7).',
                            warning: 'التحديث التلقائي يتوقف عندما تكون علامة التبويب مخفية، ويستأنف عند عودتها. لا يُغيّر التحديث أي بيانات.',
                            visualFlow: [
                                { name: 'فتح الشاشة', icon: '🖥️' },
                                { name: 'تحديث تلقائي', icon: '🔄' },
                                { name: 'معالجة البلاغ', icon: '🛠️' }
                            ],
                            prerequisites: [
                                'صلاحية عرض البلاغات أو الطلبات المعنية'
                            ],
                            steps: [
                                'افتح شاشة (بلاغات الأخطاء) أو (طلبات الطلاب).',
                                'ستظهر السجلات الجديدة تلقائياً خلال 30 ثانية، دون تحديث الصفحة.',
                                'إذا ظهرت رسالة (تعذر الاتصال)، انتظر دقيقة ثم اضغط زر التحديث في الشاشة.'
                            ],
                            outputs: ['قائمة محدّثة للبلاغات والطلبات المفتوحة'],
                            governance: 'التحديث للعرض فقط ولا يغيّر أي حالة. معالجة البلاغات تبقى محكومة بصلاحيات الشاشة وتُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-SEC-01',
                            system: 'security',
                            systemName: 'المستخدمين والأمن والصلاحيات',
                            title: 'إدارة حسابات المستخدمين وتطبيق مصفوفة الصلاحيات (RBAC Enforcement)',
                            badge: 'أمني سيادي',
                            badgeColor: 'rose',
                            role: 'مدير عام النظام (Super Admin) / مسؤول الأمن السيبراني',
                            targetSection: 'permissions',
                            targetAction: 'loadPermissionsMatrix()',
                            targetLabel: 'الانتقال لمصفوفة الصلاحيات والأدوار ↗',
                            objective: 'إنشاء حسابات المستخدمين وتعيين الأدوار (مدير، مسجل، كنترول، أستاذ) وتطبيق حوكمة الصلاحيات بدقة.',
                            hint: 'تستطيع تفعيل أو تعطيل أي صلاحية فرعية لأي دور بنقرة زر واحدة في مصفوفة الصلاحيات، وتنعكس فوراً على واجهات النظام.',
                            warning: 'أي محاولة وصول من مستخدم لرابط غير مصرح له، أو لعملية خارج نافذتها التشغيلية، تسجل فوراً في السجل الجنائي كـ UNAUTHORIZED_ACCESS_ATTEMPT مع عنوان IP. مدير الإدارة العامة (branches_director) نطاقه عام لكنه لا يملك صلاحيات حتى تُمنح له.',
                            visualFlow: [
                                { name: 'إنشاء الحساب', icon: '👤' },
                                { name: 'تعيين الدور والنطاق', icon: '🛡️' },
                                { name: 'مصفوفة الصلاحيات', icon: '🧩' },
                                { name: 'التدقيق والحراسة', icon: '🚨' }
                            ],
                            prerequisites: [
                                'قرار تعيين رسمي للموظف وتحديد مهامه الوظيفية'
                            ],
                            steps: [
                                'الدخول لقسم (مصفوفة الصلاحيات) أو (إدارة المستخدمين).',
                                'إضافة مستخدم جديد، وتعيين بيانات الدخول (البريد الرسمي، كلمة المرور، الفرع التابع له).',
                                'تحديد الدور المعتمد (مثل: branch_registrar, exam_controller, teacher). لمكتب الدراسة والامتحانات في الإدارة العامة اختر «مدير مكتب الدراسة والامتحانات»، لا الدور القديم المكتوب بجانبه (الإدارة المركزية).',
                                'اختيار التسكين الوظيفي (اختياري) من الصفات المعتمدة؛ والصفة التي تضيفها من الإعدادات الإدارية تظهر في القائمة فوراً، وهي مسمى وظيفي وليست دوراً ولا تظهر في مصفوفة الصلاحيات.',
                                'تفعيل قيد الأمان: إلزام تغيير كلمة المرور في أول تسجيل دخول.',
                                'عند أول دخول تظهر للمستخدم شاشة «تغيير كلمة المرور». يكتب الكلمة الجديدة مرتين، ولا يعمل زر الحفظ حتى تظهر علامة ✓ أمام كل الشروط (منذ 2.46.1).',
                                'من نسي كلمة المرور يراجع مدير المنظومة، وهذا مكتوب في شاشة الدخول (منذ 2.45.3): افتح «إدارة المستخدمين» واختر «إعادة ضبط كلمة المرور» أمام حسابه.',
                                'في شاشة الدخول مربع تحقق من Cloudflare (منذ 2.46.0): ينتظر المستخدم علامة النجاح ثم يضغط «تسجيل الدخول». إذا لم يظهر المربع يحدّث الصفحة أو يجرب متصفحاً آخر.',
                                'في مصفوفة الصلاحيات، يمكن تعديل أذونات كل دور على مستوى أدق الوظائف بنقرة واحدة. أما فتح الوحدات وإغلاقها فمن «الإعدادات الإدارية» ← «وحدات النظام» وحدها، وقسم الدراسة والامتحانات يظهر لكل من له صلاحية في إحدى شاشاته بلا كلمة سر (منذ 2.19.1).',
                                'لتعليق حساب دون حذفه اضغط حالته (نشط/موقوف). أما الحذف النهائي فللمدير العام وحده (راجع SOP-SEC-05).'
                            ],
                            outputs: ['حساب مستخدم محكوم بالصلاحيات', 'سياق أمني متكامل Auth/Me'],
                            governance: 'تطبيق صارم لمبدأ الدفاع في العمق (Defense-in-Depth)؛ فلا يعتمد النظام على إخفاء الأزرار فقط بل يحرس مسارات الـ API بالكامل.'
                        },
                        {
                            code: 'SOP-SEC-02',
                            system: 'security',
                            systemName: 'المستخدمين والأمن والصلاحيات',
                            title: 'فحص سجلات التدقيق الجنائي وسلسلة الهاش المشفرة (Hash Chain Audit)',
                            badge: 'تحقيق جنائي',
                            badgeColor: 'purple',
                            role: 'المراجع الجنائي والرقابي / المحقق الأكاديمي',
                            targetSection: 'audit',
                            targetAction: 'loadSystemAuditTrails()',
                            targetLabel: 'الانتقال لمركز سجلات التدقيق الجنائي ↗',
                            objective: 'متابعة وفحص كل حركة ونقرة في المنظومة، والتحقق من سلامة سلسلة الهاش المشفرة وعدم وجود أي تلاعب في البيانات.',
                            hint: 'الزر (فحص سلامة سلسلة الهاش) يقوم بعمل مسح رياضي لكافة السجلات للتأكد من عدم كسر أي ختم شمعي مشفر بين السجلات.',
                            warning: 'إذا حاول أي شخص تعديل أي رقم أو درجة مباشرة في قاعدة البيانات من الخلفية، يكتشف النظام انكسار السلسلة فوراً ويعلن حالة الإنذار.',
                            visualFlow: [
                                { name: 'تسجيل كل حركة', icon: '📝' },
                                { name: 'ختم الهاش SHA-256', icon: '🔗' },
                                { name: 'الفحص الرياضي', icon: '🧮' },
                                { name: 'كشف أي تلاعب', icon: '🚨' }
                            ],
                            prerequisites: [
                                'صلاحيات المراجعة الجنائية والرقابة العامة (audit.view)'
                            ],
                            steps: [
                                'الدخول لقسم (التدقيق الجنائي والرقابة).',
                                'استعراض السجل العام للعمليات مع فلترة حسب: (المستخدم، الفرع، نوع الحدث، التاريخ، عنوان IP).',
                                'معاينة حمولة العملية (Payload) لرؤية القيمة قبل التعديل والقيمة بعد التعديل بالضبط.',
                                'الضغط على زر (فحص سلامة سلسلة الهاش - Verify Hash Chain).',
                                'توليد تقرير النزاهة الرقمية الذي يثبت أن قاعدة البيانات لم تتعرض لأي تعديل غير قانوني.'
                            ],
                            outputs: ['تقرير النزاهة الرقمية الجنائية', 'سجل الحركات الموثق زمنياً وتشفيرياً'],
                            governance: 'سلسلة الهاش تعمل بنظام البصمة الرياضية التراكمية المستحيلة الكسر دون ترك أثر لا يقبل الشك.'
                        },
                        {
                            code: 'SOP-SEC-03',
                            system: 'security',
                            systemName: 'المستخدمين والأمن والصلاحيات',
                            title: 'النسخ الاحتياطي المشفر وإدارة الخزنة الرقمية للوثائق (Secure Vault)',
                            badge: 'أمني استراتيجي',
                            badgeColor: 'blue',
                            role: 'مدير البنية التحتية والتقنية / مسؤول النسخ الاحتياطي',
                            targetSection: 'backups',
                            targetAction: 'loadBackups()',
                            targetLabel: 'الانتقال لشاشة النسخ الاحتياطي والخزنة ↗',
                            objective: 'إنشاء النسخ الاحتياطية المشفرة لقواعد البيانات والملفات، وإدارة مفاتيح التشفير، وحماية وثائق الطلاب في الخزنة.',
                            hint: 'النسخة مشفّرة بمفتاح الخادم، فلا تُفتح دونه. النسخة العادية فيها قاعدة البيانات فقط وقائمة بمستندات الطلبة، والنسخة الكاملة (منذ 2.31.0، للمدير العام فقط) فيها قاعدة البيانات وكل المستندات في ملف واحد.',
                            warning: 'نزّل نسخة كاملة نهاية كل أسبوع واحفظها على قرص خارجي. احفظ مفتاح الخادم في مكان آخر: النسخة لا تُفتح بدونه إذا ضاع الخادم.',
                            visualFlow: [
                                { name: 'تجميع البيانات', icon: '📦' },
                                { name: 'تشفير AES-256', icon: '🔒' },
                                { name: 'التوثيق في الدفتر', icon: '📋' },
                                { name: 'التخزين الآمن', icon: '🛡️' }
                            ],
                            prerequisites: [
                                'صلاحية إدارة النسخ الاحتياطية (backups.manage)'
                            ],
                            steps: [
                                'افتح «الإعدادات الإدارية»، تبويب النسخ الاحتياطي.',
                                'اضغط «نسخة كاملة إلى جهازي» وانتظر التجهيز؛ يبدأ بعده تنزيل ملف واحد حجمه عدة جيجابايت.',
                                'إذا انقطع التنزيل فاضغط «استئناف» في قائمة تنزيلات المتصفح؛ يكمل من حيث توقف.',
                                'لتنزيل نسخة سابقة كاملة اضغط «كاملة» في سطرها من الجدول.',
                                'انقل الملف إلى قرص خارجي. تسجيل كل تنزيل محفوظ في سجل التدقيق.'
                            ],
                            outputs: ['ملف نسخة احتياطية مشفر (.enc / .zip)', 'سجل توثيق النسخ الاحتياطي المعتمد'],
                            governance: 'تخضع الخزنة الرقمية للروابط الموقعة ذات الصلاحية المؤقتة (Signed URLs) التي تنتهي بعد دقائق لمنع تسريب الوثائق.'
                        },
                        {
                            code: 'SOP-SEC-04',
                            system: 'security',
                            systemName: 'المستخدمين والأمن والصلاحيات',
                            title: 'ضبط مفتاح توقيع الوثائق الرسمية في بيئة الخادم',
                            badge: 'أمني إلزامي',
                            badgeColor: 'blue',
                            role: 'المدير العام / مكتب تقنية المعلومات',
                            targetSection: 'users',
                            targetAction: 'loadUsers()',
                            targetLabel: 'الانتقال لشاشة المستخدمين ↗',
                            objective: 'ضمان أن الوثائق الرسمية تُوقَّع بمفتاح سري من بيئة الخادم وحده، فلا يُصدر النظام ولا يتحقق من وثيقة بلا هذا المفتاح.',
                            hint: 'عند أول ترقية اجعل قيمة المفتاح مساوية لقيمة APP_KEY الحالية كي تبقى الوثائق الصادرة سابقاً قابلة للتحقق.',
                            warning: 'لا تغيّر قيمة DOCUMENT_SIGNATURE_KEY بعد إصدار وثائق؛ فالوثائق الموقّعة بالقيمة القديمة لن يمكن التحقق منها. عند الترقية الأولى اضبطها على قيمة APP_KEY الحالية.',
                            visualFlow: [
                                { name: 'تعريف المفتاح', icon: '🔑' },
                                { name: 'الإصدار الموقّع', icon: '✅' }
                            ],
                            prerequisites: [
                                'تعريف DOCUMENT_SIGNATURE_KEY في ملف البيئة على الخادم قبل إصدار أي وثيقة'
                            ],
                            steps: [
                                'على الخادم: عرّف DOCUMENT_SIGNATURE_KEY في ملف البيئة ثم امسح كاش الإعدادات. غيابه يوقف إصدار الوثائق الرسمية والتحقق منها برسالة خطأ صريحة.'
                            ],
                            outputs: ['وثائق رسمية موقّعة بمفتاح من البيئة'],
                            governance: 'محاولات الوصول المرفوضة، بما فيها العمل خارج النافذة التشغيلية، تُسجَّل في سجل التدقيق بالحدث UNAUTHORIZED_ACCESS_ATTEMPT. لا يُسجَّل فتح الصفحات العادية محاولةً مرفوضة. ولمراجعة الدرجات افتح «سجل التدقيق» ثم تبويب «الدرجات والكشوف»: يظهر من أدخل الدرجة ومتى، والطالب والمقرر، والقيمة قبل التعديل وبعده.'
                        },
                        {
                            code: 'SOP-SEC-05',
                            system: 'security',
                            systemName: 'المستخدمين والأمن والصلاحيات',
                            title: 'حذف حساب مستخدم نهائياً (للمدير العام)',
                            badge: 'أمني سيادي',
                            badgeColor: 'rose',
                            role: 'المدير العام (Super Admin) وحده',
                            targetSection: 'users',
                            targetAction: 'loadUsers()',
                            targetLabel: 'الانتقال لشاشة المستخدمين ↗',
                            objective: 'إزالة حساب لم يعد مطلوباً (موظف غادر أو حساب مكرر أو أُنشئ بالخطأ) إزالة نهائية مع حفظ أثر الحذف في سجل التدقيق.',
                            hint: 'إن كان الغرض منع الدخول فقط فعطّل الحساب بدل حذفه؛ التعطيل يُعاد تفعيله، أما الحذف فلا رجعة فيه.',
                            warning: 'لا يُحذف حسابك الشخصي ولا آخر حساب مدير عام. والحساب المرتبط بسجلات في النظام (دفعات درجات، طلبات نقل، مستندات، تمديدات نوافذ) يُرفض حذفه وتظهر رسالة تطلب تعطيله.',
                            visualFlow: [
                                { name: 'اختيار الحساب', icon: '👤' },
                                { name: 'تأكيد الحذف', icon: '⚠️' },
                                { name: 'كلمة مرور المدير', icon: '🔑' },
                                { name: 'أثر في التدقيق', icon: '📋' }
                            ],
                            prerequisites: [
                                'أن تكون مسجلاً بحساب المدير العام',
                                'التأكد من أن الحساب لا يحمل مهاماً قائمة (تسكين وظيفي أو توقيع في مستند رسمي)'
                            ],
                            steps: [
                                'افتح شاشة (المستخدمين) وابحث عن الحساب.',
                                'اضغط أيقونة سلة المهملات (حذف الحساب نهائياً)؛ لا تظهر هذه الأيقونة لغير المدير العام.',
                                'أكّد رسالة الحذف ثم أدخل كلمة مرور المدير العام عند الطلب.',
                                'عند النجاح تُحذف صلاحيات الحساب الخاصة وتسكينه وجلساته المفتوحة ويختفي من القائمة.',
                                'راجع سجل التدقيق: يظهر الحدث USER_DELETED باسم الحساب وبريده ودوره ومن نفّذ الحذف.'
                            ],
                            outputs: ['حساب محذوف نهائياً مع جلساته وصلاحياته', 'حدث USER_DELETED في سجل التدقيق'],
                            governance: 'الحذف محصور بالمدير العام في الخادم نفسه (وليس بإخفاء الزر فقط)، ويتطلب إعادة إدخال كلمة مروره، ومحدود المعدل بـ 10 محاولات في الدقيقة. محاولة غير المدير العام تُرفض وتُسجَّل UNAUTHORIZED_ACCESS_ATTEMPT.'
                        },
                        {
                            code: 'SOP-SEC-06',
                            system: 'security',
                            systemName: 'المستخدمين والأمن والصلاحيات',
                            title: 'تفعيل بوابة الأخطاء المخفية وضبط كلمة سرها (للمشرف التقني)',
                            badge: 'أمني تقني',
                            badgeColor: 'rose',
                            role: 'المشرف التقني على الخادم',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: '',
                            objective: 'تفعيل صفحة مراقبة أخطاء سرية مستقلة عن حسابات النظام، لا تُفتح إلا بكلمة سر يعرفها المشرف التقني.',
                            hint: 'تبقى البوابة معطّلة وتعيد 404 ما دام الهاش غير مضبوط في ملف البيئة.',
                            warning: 'لا تشارك رابط البوابة أو كلمة سرها. لا يكفي سرّية المسار وحده، فكلمة السر هي الحماية الفعلية. غيّر المسار الافتراضي ERROR_PORTAL_PATH.',
                            visualFlow: [
                                { name: 'توليد الهاش', icon: '🔑' },
                                { name: 'ضبط .env', icon: '⚙️' },
                                { name: 'مسح الكاش', icon: '🧹' },
                                { name: 'فتح الرابط', icon: '🔗' }
                            ],
                            prerequisites: ['وصول SSH إلى الخادم', 'كلمة سر قوية لا تقل عن 12 حرفاً'],
                            steps: [
                                'على الخادم نفّذ php artisan error-portal:hash وأدخل كلمة السر.',
                                'ضع السطر الناتج ERROR_PORTAL_PASSWORD_HASH في ملف .env، وغيّر ERROR_PORTAL_PATH إلى مسار سري يخصك.',
                                'نفّذ php artisan config:clear ثم php artisan route:clear وأعد تشغيل الخدمة.',
                                'افتح /المسار السري/ وأدخل كلمة السر؛ تنتهي الجلسة بعد 30 دقيقة خمول.',
                                'من صفحة الخطأ انسخ برومبت الإصلاح بزر (نسخ مع برومبت الإصلاح) وغيّر حالته بعد المعالجة.'
                            ],
                            outputs: ['صفحة مراقبة أخطاء مخفية محمية بكلمة سر'],
                            governance: 'تُرفض بعد 5 محاولات خاطئة لكل IP خلال 15 دقيقة، ولا تفتحها جلسة أي مستخدم في النظام ولو كان مديراً عاماً. لا تُرسل أي بيانات لجهة خارجية.'
                        },
                        {
                            code: 'SOP-SET-01',
                            system: 'settings',
                            systemName: 'الإعدادات والهيكل الإداري',
                            title: 'بناء الهيكل الإداري والوحدات التنظيمية وتنسيب الموظفين',
                            badge: 'هيكلي تنظيمي',
                            badgeColor: 'teal',
                            role: 'مدير الموارد البشرية / مدير عام المعهد',
                            targetSection: 'admin_settings',
                            targetAction: 'loadSettingsModule()',
                            targetLabel: 'الانتقال للهيكل الإداري والإعدادات ↗',
                            objective: 'رسم الشجرة التنظيمية للمعهد (أقسام، إدارات، شعب، مكاتب) وتنسيب الموظفين والأساتذة للوظائف المحددة.',
                            hint: 'ربط الموظف بالوحدة التنظيمية والمسمى الوظيفي يُظهر مسماه الرسمي تلقائياً في التوقيعات على الخطابات والمحررات الرسمية.',
                            warning: 'حذف أي وحدة تنظيمية يتبعها موظفون أو أقسام فرعية محظور حتى يتم إعادة تنسيبهم.',
                            visualFlow: [
                                { name: 'رسم الإدارات', icon: '🏢' },
                                { name: 'تحديد المسميات', icon: '💼' },
                                { name: 'تنسيب الكوادر', icon: '👥' },
                                { name: 'اعتماد الهيكل', icon: '🏛️' }
                            ],
                            prerequisites: [
                                'الهيكل التنظيمي المعتمد من مجلس إدارة المعهد'
                            ],
                            steps: [
                                'الانتقال لقسم (الإعدادات الإدارية والهيكل التنظيمي).',
                                'إضافة الوحدات التنظيمية (مثل: إدارة الشؤون التعليمية، مكتب الامتحانات، قسم الشريعة).',
                                'تعريف المسميات والمناصب الوظيفية (مثل: عميد، رئيس قسم، مسجل، مراقب لجان).',
                                'تنسيب الموظفين للوظائف المحددة مع تحديد تاريخ بدء التكليف.',
                                'حفظ الشجرة التنظيمية لتعكس التراتبية الإدارية للمعهد.'
                            ],
                            outputs: ['هيكل تنظيمي مرن ومبرمج', 'بطاقات تنسيب وظيفي للكوادر'],
                            governance: 'يضمن الهيكل الإداري وضوح المسؤوليات وسلاسة اتخاذ القرارات والاعتمادات في النظام.'
                        },
                        {
                            code: 'SOP-SET-02',
                            system: 'settings',
                            systemName: 'الإعدادات والهيكل الإداري',
                            title: 'ضبط وتعيين التوقيعات الرسمية على الشهادات والمحررات الرسمية',
                            badge: 'مستندي حرج',
                            badgeColor: 'purple',
                            role: 'المسجل العام / مدير الشؤون القانونية',
                            targetSection: 'admin_settings',
                            targetAction: 'loadSignatories()',
                            targetLabel: 'الانتقال لضبط التوقيعات الرسمية ↗',
                            objective: 'تحديد أسماء وصفات الموقعين الرسميين على كل وثيقة (إفادة قيد، كشف درجات، شهادة تخرج، إشعار حرمان).',
                            hint: 'عند تغيير مدير الفرع أو العميد، يكفي تحديث الاسم في هذه الشاشة مرة واحدة لتتغير التوقيعات تلقائياً في كافة الوثائق التي تطبع لاحقاً.',
                            warning: 'أي وثيقة رسمية تصدر بدون توقيعات معتمدة تعد لاغية لائحياً في الفروع والمقر العام.',
                            visualFlow: [
                                { name: 'اختيار نوع الوثيقة', icon: '📜' },
                                { name: 'تحديد الموقع الأول', icon: '✍️' },
                                { name: 'تحديد الموقع الثاني', icon: '🖊️' },
                                { name: 'اعتماد القالب', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'قرارات التكليف الرسمية لأصحاب المناصب التنفيذية'
                            ],
                            steps: [
                                'الانتقال لقسم (الإعدادات الإدارية) -> تبويب (الموقعون الرسميون).',
                                'اختيار نوع الوثيقة (مثل: كشف الدرجات النهائي).',
                                'تحديد الموقع الأول (مثل: رئيس الكنترول المركزي)، والموقع الثاني (مثل: عميد المعهد).',
                                'تحديد المسمى الوظيفي المطلوب ظهوره تحت التوقيع بدقة.',
                                'حفظ التكوين؛ ليتم إدراجه تلقائياً في أسفل كافة المخرجات الرسمية الصادرة من المنظومة.'
                            ],
                            outputs: ['قوالب وثائق رسمية معتمدة التوقيعات', 'توحيد المخرجات بين كافة فروع المعهد'],
                            governance: 'حماية الوثائق من العشوائية وضمان صدور المحررات بالصفة القانونية السليمة.'
                        },
                        {
                            code: 'SOP-SET-03',
                            system: 'settings',
                            systemName: 'الإعدادات والهيكل الإداري',
                            title: 'هوية المؤسسة والتقويم الأكاديمي والنوافذ الزمنية المنضبطة',
                            badge: 'حوكمة وتوقيت',
                            badgeColor: 'amber',
                            role: 'المسجل العام / مجلس إدارة المعهد',
                            targetSection: 'admin_settings',
                            targetAction: 'loadInstituteProfile()',
                            targetLabel: 'الانتقال لبيانات الهوية والتقويم ↗',
                            objective: 'ضبط ترويسة وشعار المعهد والوزارة، وتحديد النوافذ الزمنية الصارمة لبدء ونهاية القيد ورصد الامتحانات.',
                            hint: 'النوافذ الزمنية (Operational Windows) تقفل إدخال الدرجات أو قبول الطلبات آلياً بمجرد انتهاء الموعد دون الحاجة لتدخل يدوي. مواعيد الفترات وتمديدها لفرع من شاشة «فترات التقييم»، ونسخ المقررات من شاشة «المناهج والمقررات»، والصفات الوظيفية من «الإعدادات الإدارية».',
                            warning: 'فتح نافذة زمنية بعد انقضائها يتطلب إذناً كتابياً استثنائياً يُسجل في سجل التدقيق الجنائي.',
                            visualFlow: [
                                { name: 'بيانات الترويسة', icon: '🏛️' },
                                { name: 'التقويم السنوي', icon: '📅' },
                                { name: 'النوافذ الزمنية', icon: '⏰' },
                                { name: 'الإغلاق الآلي', icon: '🔒' }
                            ],
                            prerequisites: [
                                'التقويم السنوي المعتمد من وزارة التعليم'
                            ],
                            steps: [
                                'الدخول لقسم (الإعدادات الإدارية) -> تبويب (ملف المعهد والترويسة).',
                                'تدوين: اسم الدولة، الوزارة المشرفة، اسم المعهد، أرقام الهواتف، والعنوان والشعار المائي.',
                                'العطل الرسمية وأيام الدراسة من صفحة «التقويم والسنة الدراسية»، والنوافذ من شاشة «فترات التقييم».',
                                'تحديد تاريخ بداية ونهاية نافذة قبول الطلاب، ونافذة رصد أعمال السنة، ونافذة امتحانات الدور الأول.',
                                'يقفل النظام استلام أي طلبات أو تعديلات تلقائياً بمجرد حلول الساعة 23:59 من تاريخ الإغلاق المحدد.',
                                'كل محاولة من فرع للعمل خارج نافذته (مغلقة أو موقوفة أو غير مهيّأة أو لم تبدأ) تُرفض وتُسجَّل في التدقيق كـ UNAUTHORIZED_ACCESS_ATTEMPT؛ والفرع لا يعمل بعد الإغلاق إلا بتمديد معتمد لفرعه وحده.'
                            ],
                            outputs: ['ترويسة رسمية موحدة لكافة التقارير', 'نوافذ زمنية منضبطة برمجياً لمنع التسيب'],
                            governance: 'يقفل النظام استلام أي طلبات تلقائياً بمجرد حلول موعد الإغلاق اللائحي المعتمد.'
                        },
                        {
                            code: 'SOP-MON-01',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات وصحة الخادم',
                            title: 'مراقبة أخطاء النظام الحية ومعالجة بلاغات الخلل البرمجي',
                            badge: 'تشغيلي تقني',
                            badgeColor: 'rose',
                            role: 'مهندس الدعم الفني / مدير إدارة تكنولوجيا المعلومات',
                            targetSection: 'system_errors',
                            targetAction: 'loadSystemErrors()',
                            targetLabel: 'الانتقال لمركز مراقبة الأخطاء الحية ↗',
                            objective: 'رصد أي خطأ برمجي أو فشل في الاتصال يحدث للمستخدمين في أي فرع فورياً ومعالجته لضمان صفرية التوقف.',
                            hint: 'تقوم المنظومة باصطياد أي استثناء برمجي في المتصفح أو الخادم وحفظه متضمناً رقم سطر الكود ومعرف المستخدم لسرعة حله.',
                            warning: 'تكرار حدوث أي خطأ أمني من نفس عنوان IP يُنبه تلقائياً باحتمالية وجود محاولة فحص ثغرات أو هجوم.',
                            visualFlow: [
                                { name: 'اصطياد الخطأ فوراً', icon: '🪲' },
                                { name: 'حفظ التفاصيل والمسار', icon: '📋' },
                                { name: 'إشعار الدعم الفني', icon: '🚨' },
                                { name: 'المعالجة الفورية', icon: '🛠️' }
                            ],
                            prerequisites: [
                                'صلاحيات مراقبة النظام (system.monitor)'
                            ],
                            steps: [
                                'الدخول لقسم (مراقبة أخطاء النظام وصحة الخادم).',
                                'استعراض سجل الأخطاء اللحظية مع تتبع درجة الخطورة: [حرجة - Critical]، [متوسطة - Warning]، [تنبيه - Notice].',
                                'معاينة تتبع المكدس (Stack Trace) والصفحة التي وقع فيها الخلل وجهاز المستخدم المتأثر.',
                                'تطبيق التصحيح اللازم من فريق التطوير وتحديد البلاغ كـ [تم الحل - Resolved].',
                                'تفريغ السجلات القديمة تلقائياً بعد مرور 30 يوماً للحفاظ على سرعة الخادم.'
                            ],
                            outputs: ['شاشة مراقبة لحظية للأداء والاستقرار', 'تقارير جودة الكود البرمجي وصفرية الأعطال'],
                            governance: 'ضمان الاستدامة التشغيلية وعدم تعطل أي فرع أو موظف أثناء فترات الامتحانات الحرجة.'
                        },
                        {
                            code: 'SOP-SAF-01',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات وصحة الخادم',
                            title: 'التحقق من أن النسخة الاحتياطية تشمل قاعدة البيانات وخزنة المستندات المشفّرة',
                            badge: 'تشغيلي تقني',
                            badgeColor: 'rose',
                            role: 'مهندس الدعم الفني / المدير العام',
                            targetSection: 'backups',
                            targetAction: 'loadBackupsList()',
                            targetLabel: 'الانتقال لمركز النسخ الاحتياطي ↗',
                            objective: 'ضمان أن كل نسخة احتياطية تحتوي قاعدة البيانات ومستندات الطلبة المشفّرة معاً، حتى تكون الاستعادة كاملة عند أي عطل.',
                            hint: 'منذ الإصدار 2.5.11 تُنسخ المستندات المشفّرة مرة واحدة إلى مرآة ثابتة (storage/app/backups/vault_mirror) ويُضاف الجديد فقط، والنسخة الليلية تحوي قاعدة البيانات وقائمة ببصمات المستندات. الاستعادة تحتاج النسخة والمرآة معاً.',
                            warning: 'لا تحذف مجلد vault_mirror أبداً. لنسخة تُحفظ خارج الخادم استعمل زر «نسخة كاملة إلى جهازي». النسخ السابقة للإصدار 2.5.9 لا تحتوي المستندات.',
                            visualFlow: [
                                { name: 'تشغيل النسخ', icon: '💾' },
                                { name: 'فحص عدد ملفات الخزنة', icon: '🔍' },
                                { name: 'مطابقة البصمة', icon: '🔐' },
                                { name: 'توثيق النتيجة', icon: '📋' }
                            ],
                            prerequisites: [
                                'صلاحية المدير العام لإدارة النسخ الاحتياطية',
                                'مساحة فارغة على الخادم لا تقل عن ثلاثة أضعاف حجم storage/app/private'
                            ],
                            steps: [
                                'قبل النشر: أخذ نسخة يدوية من مجلد storage/app/private وتسجيل مسارها وحجمها.',
                                'بعد النشر: تشغيل الأمر php artisan iiis:backup-run --type=scheduled مرة واحدة يدوياً.',
                                'التأكد من ظهور سجل جديد مكتمل في مركز النسخ الاحتياطي ونجاح فحص النزاهة.',
                                'مراجعة بيان النسخة (manifest): الحقل vault_files يجب أن يساوي تقريباً عدد ملفات storage/app/private/secure_vault، وcopied_files يكون كبيراً في أول تشغيل ثم صغيراً (المستندات الجديدة فقط).',
                                'إنشاء نسخة من الشاشة يستغرق نحو دقيقتين، وتظهر في السجل عند اكتمالها ولو أُغلقت الشاشة. أما «نسخة كاملة إلى جهازي» فاترك الشاشة مفتوحة حتى يبدأ التنزيل (منذ 2.45.4).',
                                'النسخ المأخوذة من الشاشة قبل الإصدار 2.45.6 لا تحوي قاعدة البيانات. لا تعتمد عليها، وخذ نسخة جديدة أو استعمل النسخة الليلية.',
                                'مرة شهرياً على الأقل: تنزيل «نسخة كاملة إلى جهازي» وحفظها على قرص خارجي. لا تُكتب على الخادم، فلا يلزم حذف شيء منه.',
                                'في صباح اليوم التالي التأكد من نجاح النسخة الليلية المجدولة (02:00).',
                                'عند الاستعادة: تُرفض النسخة التي لا تحوي ملف قاعدة البيانات، وتُحفظ نسخة من القاعدة الحالية بجانبها باسم ‎.pre-restore‎ قبل الاستبدال. أعد تشغيل الخدمة بعد الاستعادة مباشرة (منذ 2.20.1).',
                                'الاستعادة من الشاشة تستغرق دقائق لأنها تفحص كل مستندات الطلبة. لا تعد الضغط ولا تعد تشغيل الخدمة قبل أن تنتهي (منذ 2.45.5).'
                            ],
                            outputs: ['نسخة احتياطية كاملة تشمل المستندات المشفّرة', 'سجل تحقق موثّق في قائمة فحص الإصدار'],
                            governance: 'لا يُعتبر النسخ الاحتياطي ناجحاً ما لم تتضمن النسخة قاعدة البيانات والمستندات معاً.'
                        },
                        {
                            code: 'SOP-SAF-02',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات وصحة الخادم',
                            title: 'أخذ لقطة قاعدة البيانات قبل النشر واستعادتها عند فشل الترحيل',
                            badge: 'تشغيلي تقني',
                            badgeColor: 'rose',
                            role: 'مهندس الدعم الفني / المدير العام',
                            targetSection: 'backups',
                            targetAction: 'loadBackupsList()',
                            targetLabel: 'الانتقال لمركز النسخ الاحتياطي ↗',
                            objective: 'ضمان وجود لقطة سليمة من قاعدة البيانات قبل كل ترحيل، ومعرفة خطوات الاستعادة إن فشل الترحيل.',
                            hint: 'يأخذ سكربت النشر لقطة تلقائياً بالأمر iiis:predeploy-backup قبل الترحيل، ويضع النظام في وضع الصيانة أثناء النشر. اللقطة في المجلد /var/backups/iiis_erp/predeploy ومعها ملف manifest يحوي البصمة sha256. لا تُحذف هذه اللقطات بسياسة الاحتفاظ الليلية.',
                            warning: 'عند فشل الترحيل يبقى النظام في وضع الصيانة ولا تُستعاد القاعدة تلقائياً. اتبع دليل الاستعادة docs/ops/restore-runbook.md ولا تعد تشغيل الخدمة قبل التحقق من اللقطة. يرفض سكربت النشر العمل إن وُجدت تعديلات غير محفوظة.',
                            visualFlow: [
                                { name: 'نشر', icon: '🚀' },
                                { name: 'لقطة قبل الترحيل', icon: '💾' },
                                { name: 'ترحيل', icon: '🗄️' },
                                { name: 'عند الفشل: استعادة', icon: '♻️' }
                            ],
                            prerequisites: [
                                'صلاحية الوصول للخادم والمدير العام',
                                'مساحة فارغة لا تقل عن ثلاثة أضعاف حجم قاعدة البيانات والملفات'
                            ],
                            steps: [
                                'قبل النشر: التأكد من خلو شجرة العمل من التعديلات غير المحفوظة، واختيارياً تشغيل النشر مع الخيار -Rehearse لتجربة الترحيل على نسخة.',
                                'أثناء النشر: التأكد من طباعة السطر Predeploy snapshot مع مسار اللقطة.',
                                'أثناء النشر: يرى الزوار صفحة «الموقع تحت الصيانة مؤقتاً» مع شعار المعهد، وتفتح الموقع تلقائياً لمن تركها مفتوحة (منذ 2.44.2).',
                                'بعد النشر: مراجعة manifest والتأكد أن البصمة وفحص السلامة سليمان.',
                                'عند الفشل: عدم إعادة تشغيل الخدمة، والتحقق من بصمة اللقطة، ثم الاستعادة وفق خطوات docs/ops/restore-runbook.md.',
                                'بعد الاستعادة: تشغيل php artisan audit:verify-chain والتأكد من سلامة النظام قبل إخراجه من وضع الصيانة.'
                            ],
                            outputs: ['لقطة موثّقة قبل كل ترحيل', 'تقرير نجاح النشر أو الاستعادة'],
                            governance: 'لا يُنفَّذ أي ترحيل على بيانات الإنتاج دون لقطة سليمة موثّقة قبله.'
                        },
                        {
                            code: 'SOP-SAF-03',
                            system: 'students',
                            systemName: 'شؤون الطلبة',
                            title: 'ماذا تفعل عند رفض حذف طالب أو مستخدم أو فرع لوجود سجلات مرتبطة',
                            badge: 'إداري',
                            badgeColor: 'amber',
                            role: 'المدير العام / مدير الفرع',
                            targetSection: 'users',
                            targetAction: 'loadUsers()',
                            targetLabel: 'الانتقال لشاشة المستخدمين ↗',
                            objective: 'التعامل الصحيح عندما يرفض النظام الحذف برمز 409 بدل فقد الدرجات والحضور والوثائق المرتبطة.',
                            hint: 'لا يمكن حذف طالب أو مستخدم أو فرع أو عام دراسي أو مرحلة أو قسم أو مقرر أو فصل ارتبطت به سجلات. تذكر الرسالة أنواع السجلات وأعدادها وتقترح البديل، وتُسجَّل المحاولة في سجل التدقيق بالحدث DELETION_BLOCKED.',
                            warning: 'الرفض حماية مقصودة وليس خللاً. لا تحاول الالتفاف عليه بحذف السجلات المرتبطة يدوياً. نسخ المقررات لعام آخر لم يعد يحذف مقررات العام الهدف.',
                            visualFlow: [
                                { name: 'محاولة حذف', icon: '🗑️' },
                                { name: 'رفض 409 مع الأسباب', icon: '⛔' },
                                { name: 'تطبيق البديل', icon: '📦' },
                                { name: 'توثيق', icon: '📋' }
                            ],
                            prerequisites: [
                                'صلاحية المدير العام أو مدير الفرع حسب الكيان'
                            ],
                            steps: [
                                'قراءة رسالة الرفض وتحديد السجلات المرتبطة والبديل المقترح.',
                                'للطالب: استخدام الأرشفة بدل الحذف.',
                                'للمستخدم: تعطيل الحساب بدل حذفه.',
                                'للفرع أو العام الدراسي أو المرحلة: إغلاق أو تعطيل الكيان بدل حذفه.',
                                'عند الشك في أن الحذف مطلوب فعلاً (مثل بيانات مدخلة بالخطأ دون أي سجلات): رفع الحالة للمدير العام وتوثيق السبب.'
                            ],
                            outputs: ['كيان مؤرشف أو معطّل بدل المحذوف', 'قيد DELETION_BLOCKED في سجل التدقيق'],
                            governance: 'لا تُحذف الكيانات المرتبطة بسجلات رسمية؛ البديل هو الأرشفة أو التعطيل أو الإغلاق.'
                        },
                        {
                            code: 'SOP-SAF-04',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات وصحة الخادم',
                            title: 'التحقق من سلسلة سجل التدقيق وفهم LEGACY_BREAK وV2_BREAK',
                            badge: 'تحقيق جنائي',
                            badgeColor: 'purple',
                            role: 'المراجع الرقابي / مهندس الدعم الفني',
                            targetSection: 'audit',
                            targetAction: 'loadSystemAuditTrails()',
                            targetLabel: 'الانتقال لمركز سجلات التدقيق ↗',
                            objective: 'التأكد دورياً من أن سجل التدقيق لم يُعدَّل، وتمييز الكسر القديم المعروف عن كسر جديد يستوجب التحقيق.',
                            hint: 'سجل التدقيق يُضاف إليه فقط ولا يُعدَّل ولا يُحذف. الأمر php artisan audit:verify-chain يتحقق من السلسلة (خيارات --json و--strict و--from-seq). LEGACY_BREAK كسر قديم معلوماتي ناتج عن استعادة نسخة احتياطية سابقة، ولا يعني تلاعباً جديداً. V2_BREAK كسر في السلسلة الجديدة ويُعدّ فشلاً ويصدر عنه تنبيه حرج.',
                            warning: 'عند V2_BREAK: لا تحذف أو تعدّل أي سجل، واحفظ نسخة من قاعدة البيانات الحالية، ثم ارفع الحالة للمدير العام فوراً.',
                            visualFlow: [
                                { name: 'تشغيل الفحص', icon: '🔍' },
                                { name: 'قراءة النتيجة', icon: '📋' },
                                { name: 'LEGACY أو V2؟', icon: '⚖️' },
                                { name: 'تصعيد عند V2', icon: '🚨' }
                            ],
                            prerequisites: [
                                'صلاحية الوصول للخادم'
                            ],
                            steps: [
                                'تشغيل php artisan audit:verify-chain بعد كل نشر، ويعمل مجدولاً كل ليلة ويظهر ناتجه في سجل الصباح.',
                                'إن كانت النتيجة سليمة (رمز الخروج 0) تُوثَّق وتنتهي العملية.',
                                'إن ظهر LEGACY_BREAK فقط: يُوثَّق كمعلومة قديمة معروفة دون تصعيد.',
                                'إن ظهر V2_BREAK: تُحفظ نسخة فورية من القاعدة ويُصعَّد للمدير العام ولا يُعاد ضبط أي شيء.',
                                'للفحص التفصيلي: استخدام الخيار --json أو --from-seq لتحديد موضع الكسر.'
                            ],
                            outputs: ['نتيجة فحص موثّقة', 'تصعيد موثّق عند V2_BREAK'],
                            governance: 'أي كسر في السلسلة الجديدة يُعامل كحادثة أمنية حتى يثبت العكس.'
                        }
                        ,
                        {
                            code: 'SOP-REG-01',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تسجيل طالب جديد عبر المعالج ذي الخمس خطوات، وتعديل متطلبات التسجيل من الإعدادات',
                            badge: 'دوري أساسي',
                            badgeColor: 'emerald',
                            role: 'مسجل شؤون الطلبة بالفرع / مدير الإعدادات',
                            targetSection: 'students',
                            targetAction: 'openAddStudentModal()',
                            targetLabel: 'فتح معالج تسجيل طالب جديد ↗',
                            objective: 'إدخال ملف الطالب خطوة بخطوة دون تاريخ ميلاد افتراضي، والتأكد من كل المتطلبات قبل الاعتماد، وضبط قائمة الحقول والمستندات الإلزامية من الإعدادات دون تعديل برمجي.',
                            hint: 'الخطوة التالية تفتح فقط بعد استيفاء الخطوة الحالية، وقائمة «ما الناقص» تبين ما يلزم. اسم الأم إلزامي دون اشتراط عدد كلمات، والتقرير الطبي إلزامي للطالب الكفيف فقط. تُعدَّل المتطلبات من الإعدادات > متطلبات التسجيل وتطبق فوراً على الواجهة والخادم معاً.',
                            warning: 'لا يُعتمد التسجيل بدون مستند إلزامي أو بدون التقرير الطبي للكفيف. لا يُحفظ تاريخ ميلاد افتراضي، والحقل الفارغ يعني أن البيانات ناقصة.',
                            visualFlow: [
                                { name: 'البيانات الشخصية', icon: '📝' },
                                { name: 'ولي الأمر والاتصال', icon: '📞' },
                                { name: 'الدراسة', icon: '🎓' },
                                { name: 'الصحة والمستندات', icon: '📎' },
                                { name: 'المراجعة والاعتماد', icon: '✅' }
                            ],
                            prerequisites: [
                                'حساب مسجل شؤون الطلبة بفرع الطالب',
                                'صلاحية «تسجيل طالب جديد بالفرع» مفتوحة للحساب؛ إن كانت مغلقة لا يظهر زر «إضافة طالب جديد»، وتفتحها الإدارة العامة من مصفوفة الصلاحيات',
                                'الرقم الوطني أو جواز السفر حسب تصنيف الجنسية',
                                'صورة شخصية وصورة المستندات الإلزامية. تُقبل الصورة الملتقطة بالهاتف كما هي وتُحفظ معتدلة، والحد 10 ميجابايت و50 ميجابكسل (منذ 2.44.1)'
                            ],
                            steps: [
                                'افتح معالج التسجيل؛ حقل تاريخ الميلاد فارغ، أدخله بنفسك.',
                                'أكمل كل خطوة حتى تختفي نقاطها من قائمة «ما الناقص»؛ الخطوات المغلقة لا تُفتح بالنقر أو بلوحة المفاتيح.',
                                'لتعديل الإلزامي والاختياري: الإعدادات > متطلبات التسجيل (مدير النظام فقط)، ثم أعد فتح المعالج.',
                                'في الخطوة الخامسة تظهر المستندات الناقصة؛ الزر يُفعَّل عند اكتمال كل الإلزامي.',
                                'تُحفظ المسودة في «مسوداتي» عند الإغلاق المؤقت وتستعاد بقيمها والملفات المرفوعة.'
                            ],
                            outputs: ['ملف طالب مكتمل مع رقم القيد بعد الاعتماد، أو مسودة محفوظة'],
                            governance: 'كل تعديل لقائمة المتطلبات يُسجَّل في سجل التدقيق مع السبب والقيمة السابقة. الحفظ كمسودة لا يصدر رقم قيد.'
                        },
                        {
                            code: 'SOP-REG-02',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'طلب التسجيل الاستثنائي من داخل الاستمارة، وقرار الإدارة العامة المرقّم ورقم القيد التلقائي',
                            badge: 'قرار مركزي',
                            badgeColor: 'purple',
                            role: 'مسجل الفرع (تقديم) / الإدارة العامة (قرار)',
                            targetSection: 'student_workflow',
                            targetAction: 'loadWorkflowData()',
                            targetLabel: 'فتح الطلبات المركزية ↗',
                            objective: 'تسجيل طالب يتطلب موافقة مركزية (تجاوز السن، أو جنسية غير ليبية، أو الصف الثاني أو الثالث، أو تسجيل متأخر) دون مغادرة الاستمارة، واتخاذ القرار المركزي بعلم الأسباب.',
                            hint: 'عند ظهور لوحة «تعذر التسجيل المباشر» تحدد الأسباب تلقائياً. اكتب سبب الطلب وارفع المستندات المطلوبة ثم أرسل؛ يصل الطلب لقائمة الإدارة العامة برقم الطلب. عند الرفض يبقى الملف محفوظاً بحالة «مرفوض» ولا يُحذف.',
                            warning: 'لا يصدر رقم القيد إلا بعد اعتماد الإدارة العامة. قرار الرفض لا يحذف أي بيانات. قرارات الصف الثاني والثالث تتطلب صلاحية نوع الطلب.',
                            visualFlow: [
                                { name: 'تعذر التسجيل المباشر', icon: '⛔' },
                                { name: 'إرسال الطلب', icon: '📨' },
                                { name: 'قرار مرقّم', icon: '🔢' },
                                { name: 'رقم القيد أو مرفوض', icon: '🎓' }
                            ],
                            prerequisites: [
                                'سبب مكتوب للطلب',
                                'المستندات المطلوبة لنوع الاستثناء (جواز وإقامة لغير الليبي، وولي أمر لطالب قاصر)'
                            ],
                            steps: [
                                'في الاستمارة اضغط «طلب تسجيل استثنائي» بعد ظهور سبب المنع.',
                                'اكتب السبب وارفع المستندات، ثم أرسل: يُنشأ الطالب بحالة معلّقة دون رقم، ويُنشأ طلب واحد يحمل كل الأسباب.',
                                'في الإدارة العامة افتح الطلب واطلب المراجعة، ثم اعتمد أو ارفض مع سبب القرار.',
                                'عند الاعتماد يُمنح الطالب رقم القيد تلقائياً ويصل إشعار للفرع بالرقم ورقم القرار.',
                                'عند الرفض تصل للفرع ملاحظة بالسبب، ويمكن إعادة الرفع من الملف نفسه.'
                            ],
                            outputs: ['قرار مرقّم (AD-YYYY-NNNNNN) لكل طلب', 'رقم قيد عند الاعتماد', 'ملف مرفوض محفوظ عند الرفض'],
                            governance: 'القرار المركزي لا يُعدَّل ولا يُحذف؛ التصحيح بقرار لاحق يشير إليه. تكرار الهوية (طلب معلّق أو طالب قائم) يُرفض بالرسالة الصحيحة.'
                        },
                        {
                            code: 'SOP-REG-03',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'طلب تعديل البيانات الأساسية بعد الاعتماد، ومراجعة القيمة القديمة والجديدة من الإدارة العامة',
                            badge: 'تعديل مقيّد',
                            badgeColor: 'amber',
                            role: 'مسجل الفرع (طلب) / الإدارة العامة (مراجعة واعتماد)',
                            targetSection: 'student_workflow',
                            targetAction: 'loadWorkflowData()',
                            targetLabel: 'فتح طلبات التعديل المركزية ↗',
                            objective: 'تعديل الاسم والتاريخ والجنس والجنسية وما شابهها بعد اعتماد الطالب يمر عبر طلب موثّق، لأن هذه البيانات مقفلة بعد الاعتماد.',
                            hint: 'عند ظهور رسالة القفل اضغط «طلب تعديل بيانات»، واكتب السبب وأرفق المستند الداعم. الهاتف والعنوان يُعدَّلان مباشرة دون طلب.',
                            warning: 'إذا خلط الحفظ حقولاً أساسية وغير أساسية يُرفض الحفظ كله (CORE_DATA_LOCKED) ولا يُحفظ جزء منه. التعديل المباشر من الإدارة العامة يتطلب سبباً وينتج قراراً.',
                            visualFlow: [
                                { name: 'القفل', icon: '🔒' },
                                { name: 'طلب تعديل', icon: '✍️' },
                                { name: 'مراجعة القيمتين', icon: '⚖️' },
                                { name: 'اعتماد أو رفض', icon: '✅' }
                            ],
                            prerequisites: [
                                'سبب التعديل ومستند داعم',
                                'الحقول المطلوب تغييرها (القيمة القديمة والجديدة)'
                            ],
                            steps: [
                                'في تعديل الطالب غيّر الحقل، ثم اضغط «طلب تعديل بيانات» واكتب السبب.',
                                'تظهر الطلبات في الإدارة العامة مع القيمة القديمة والجديدة جنباً إلى جنب.',
                                'تعتمد الإدارة العامة كل الحقول المطلوبة أو ترفض الطلب مع سبب؛ الرفض يُبقي البيانات كما هي.',
                                'بعد الاعتماد يُكتب الحقل ويُسجَّل القرار ويصل إشعار للفرع.',
                                'إذا تغيّرت السنة الدراسية أو صفة القيد (نظامي / انتساب) يُصحَّح قيد الطالب في العام المفتوح تلقائياً: يخرج من كشوف الرصد السابقة وينضم إلى كشوف سنته أو صفته الجديدة عند مزامنتها. لا يتم ذلك إن كان قيد العام نهائياً (منقول، راسب، متخرج...)؛ عندها يُرفض التعديل ويُستعمل طلب تغيير القيد.'
                            ],
                            outputs: ['قرار تعديل مرقّم', 'سجل قيمة قديمة وجديدة في التدقيق'],
                            governance: 'البيانات الأساسية تُعدَّل بقرار مركزي فقط. أي تعديل مباشر من الإدارة العامة يتطلب سبباً ويُسجَّل قراراً مستقلاً.'
                        },
                        {
                            code: 'SOP-REG-04',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات وصحة الخادم',
                            title: 'تنبيهات المواعيد النهائية للتسجيل، والتحقق منها بالأمر التجريبي قبل تفعيل الجدولة',
                            badge: 'مراقبة',
                            badgeColor: 'blue',
                            role: 'مدير النظام / مهندس الدعم الفني',
                            targetSection: 'dashboard',
                            targetAction: 'loadBranchNotices()',
                            targetLabel: 'عرض الإشعارات والتنبيهات ↗',
                            objective: 'إعلام الفروع قبل إغلاق نافذة التسجيل بسبعة أيام وثلاثة أيام ويوم واحد ويوم الإغلاق، وتمكين التحقق من الجدولة دون إرسال أي إشعار.',
                            hint: 'اللافتات تُحسب مباشرة عند فتح لوحة الفرع. الإشعارات المكتوبة تُرسَل بالأمر windows:send-deadline-alerts، ولا يتكرر الإشعار لنفس الفرع والنافذة.',
                            warning: 'لا يعمل الأمر تلقائياً قبل إضافة سطر المهمة المجدولة (cron) الذي يوافق عليه العميل؛ حتى ذلك تظهر اللافتات دون إشعارات مكتوبة.',
                            visualFlow: [
                                { name: 'نافذة التسجيل', icon: '🗓️' },
                                { name: 'حساب الأيام', icon: '🔢' },
                                { name: 'لافتة الفرع', icon: '🔔' },
                                { name: 'إشعار مرة واحدة', icon: '📨' }
                            ],
                            prerequisites: [
                                'تاريخ نهاية نافذة التسجيل مضبوط في إعدادات النوافذ',
                                'صلاحية الوصول للخادم لتشغيل الأمر'
                            ],
                            steps: [
                                'للتحقق دون إرسال: شغّل php artisan windows:send-deadline-alerts --dry-run وقارن الناتج بالنوافذ المتوقعة.',
                                'تأكد أن اللافتة تظهر في لوحة فرع صاحب النافذة فقط. اللافتات صندوق واحد فيه سطر لكل فترة، والإدارة العامة ترى كل فترة مرة واحدة.',
                                'عند موافقة العميل فقط: أضف سطر المهمة المجدولة الموثّق في docs/ops/release-checklist.md.',
                                'بعد الإضافة راجع سجل التنفيذ في الساعة التالية.'
                            ],
                            outputs: ['ناتج التجربة بدون إرسال', 'سجل تنفيذ الجدولة'],
                            governance: 'الإرسال غير مكرر: تشغيله مرتين أو متأخراً لا يكرر الإشعار. النافذة المنتهية منذ أكثر من سبعة أيام لا تُرسل لها إشعارات.'
                        },
                        {
                            code: 'SOP-REG-05',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'البحث عن قرار مرقّم وطباعته، وربطه بالطلب والطالب',
                            badge: 'مرجعي',
                            badgeColor: 'slate',
                            role: 'مسجل الفرع / موظف الإدارة العامة',
                            targetSection: 'student_workflow',
                            targetAction: 'loadWorkflowData()',
                            targetLabel: 'فتح الطلبات والقرارات ↗',
                            objective: 'العثور على أي قرار صادر برقمه (AD-YYYY-NNNNNN) وطباعته، ومعرفة الطلب والطالب المرتبطين به.',
                            hint: 'يظهر القرار في تفاصيل الطلب المركزي، وزر الطباعة يظهر فقط عند وجود قرار. الفرع يرى قراراته فقط، والإدارة العامة ترى الكل.',
                            warning: 'القرار الصادر لا يُعدَّل ولا يُحذف. إن كان القرار خاطئاً يُصدر قرار لاحق يشير إليه.',
                            visualFlow: [
                                { name: 'رقم القرار', icon: '🔎' },
                                { name: 'تفاصيل الطلب', icon: '📋' },
                                { name: 'طباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'رقم القرار بصيغة AD-YYYY-NNNNNN',
                                'صلاحية عرض الطلبات المركزية'
                            ],
                            steps: [
                                'افتح الطلبات المركزية وابحث بالرقم أو بنوع الطلب أو بالطالب.',
                                'افتح الطلب؛ يظهر رقم القرار والنتيجة والتاريخ.',
                                'اضغط الطباعة لإنتاج نسخة القرار الرسمية بتوقيعات الجهات المعتمدة.'
                            ],
                            outputs: ['نسخة مطبوعة من القرار المرقّم'],
                            governance: 'الاطلاع والطباعة لا ينشئان قراراً ولا يغيّران أي بيانات.'
                        }
                        ,
                        {
                            code: 'SOP-ACA-01',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'إدارة الأعوام الدراسية وتسمياتها الميلادية والهجرية',
                            badge: 'دوري أساسي',
                            badgeColor: 'emerald',
                            role: 'مدير النظام / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'ac_years',
                            targetAction: '',
                            targetLabel: 'فتح الأعوام الدراسية ↗',
                            objective: 'إنشاء العام الدراسي وتفعيله وإغلاقه، وضبط تسميته الميلادية والهجرية قبل أن تعتمد عليها الفترات والقواعد.',
                            hint: 'دورة الحياة: مسودة ← نشط ← مغلق، ويوجد عام نشط واحد فقط. التسمية الهجرية تُقترح تلقائياً وتظهر بعلامة «مقترحة» إلى أن تحفظها بنفسك. الأعوام التاريخية مخفية من قوائم الاختيار ولا تظهر إلا بخيار إظهارها.',
                            warning: 'تعديل التسمية يتطلب سبباً مكتوباً ويُوثَّق في سجل التدقيق. لا يُحذف عام له بيانات مرتبطة؛ يعرض النظام الموانع بدل الحذف. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'عام جديد', icon: '📅' },
                                { name: 'تسميتان', icon: '🏷️' },
                                { name: 'تفعيل', icon: '✅' },
                                { name: 'إغلاق', icon: '🔒' }
                            ],
                            prerequisites: [
                                'صلاحية إدارة الأعوام الدراسية (academic_years.manage)',
                                'تاريخا بداية العام ونهايته'
                            ],
                            steps: [
                                'افتح «الأعوام الدراسية» من مجموعة «الأعوام والقواعد» واضغط إنشاء عام.',
                                'أدخل الرمز والاسم والتاريخين؛ تُقترح التسميتان الميلادية والهجرية.',
                                'راجع التسمية الهجرية وعدّلها عند الحاجة مع كتابة السبب، فتزول علامة «مقترحة».',
                                'فعّل العام عند بدايته بعد تأكيد النافذة؛ ويُغلق العام المنتهي بسبب مكتوب.'
                            ],
                            outputs: [
                                'عام دراسي بتسميتين موثّقتين',
                                'سجل تدقيق لكل تعديل'
                            ],
                            governance: 'لا تُفعَّل الأعوام ولا تُغلق إلا بصلاحية الإدارة، ويُراجع المدير قبل إغلاق عام ما زالت نتائجه قيد الاعتماد.'
                        },
                        {
                            code: 'SOP-ACA-02',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'ضبط تواريخ فترات التقييم العشر وتمديدها لفرع',
                            badge: 'دوري أساسي',
                            badgeColor: 'amber',
                            role: 'رئيس قسم الدراسات والامتحانات / مدير الفرع (التمديد)',
                            targetSection: 'ac_periods',
                            targetAction: '',
                            targetLabel: 'فتح فترات التقييم ↗',
                            objective: 'تحديد تواريخ فتح الفترات العشر لكل عام، ومنح فرع واحد تمديداً محدداً بسبب مكتوب دون التأثير على بقية الفروع.',
                            hint: 'الفترات: التسجيل، أعمال الفصل الأول، أعمال الفترة الأولى والثانية، امتحان الفصل الأول، أعمال الفصل الثاني، امتحان الفصل الثاني، امتحان الدبلوم النهائي، الدور الثاني، الدور الثاني للدبلوم. يمكن نسخ التواريخ من عام آخر ثم تعديلها.',
                            warning: 'التمديد يخص فرعاً واحداً ويتطلب سبباً وتاريخ انتهاء جديداً، ويمكن إلغاؤه. تأكد من وجود إصدار قواعد منشور للعام قبل فتح أي فترة غير التسجيل. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'العام', icon: '📅' },
                                { name: 'تواريخ', icon: '🗓️' },
                                { name: 'تمديد فرع', icon: '⏳' },
                                { name: 'تحقق', icon: '🔎' }
                            ],
                            prerequisites: [
                                'عام دراسي قائم',
                                'صلاحية ضبط الفترات (periods.manage) أو صلاحية منح الاستثناء للتمديد'
                            ],
                            steps: [
                                'اختر العام في «فترات التقييم».',
                                'أدخل تاريخ البداية والنهاية لكل فترة واحفظها، أو انسخ التواريخ من عام سابق. إن كانت البداية خارج حدود العام حُفظت الفترة وظهر تحذير.',
                                'لتمديد فرع: اضغط تمديد على الفترة، اختر الفرع والتاريخ الجديد واكتب السبب.',
                                'استخدم فحص الإتاحة للتأكد من حالة الفترة لفرع معين.'
                            ],
                            outputs: [
                                'فترات معرّفة التواريخ للعام',
                                'تمديدات فرعية موثّقة بأسبابها'
                            ],
                            governance: 'كل تمديد يُسجَّل بسببه ومن منحه، ولا يغيّر تواريخ بقية الفروع.'
                        },
                        {
                            code: 'SOP-ACA-03',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'إدارة المقررات والشُّعب وربط المقررات القديمة',
                            badge: 'دوري أساسي',
                            badgeColor: 'sky',
                            role: 'رئيس قسم الدراسات والامتحانات',
                            targetSection: 'ac_subjects',
                            targetAction: '',
                            targetLabel: 'فتح الكتالوج والشُّعب ↗',
                            objective: 'الحفاظ على كتالوج ثابت للمقررات والشُّعب، وربط المقررات القديمة بمقرر الكتالوج المقابل لها.',
                            hint: 'الكتالوج ثابت عبر الأعوام، ويمكن حفظ اسم المقرر لكل عام على حدة وتحديد مقرر مكافئ. من تبويب الشُّعب تُدار الشُّعب وتُفعَّل أو تُعطَّل، وتُربط المقررات القديمة غير المربوطة بمقررات الكتالوج.',
                            warning: 'الربط لا يحذف المقرر القديم ولا يغيّر درجاته. تحقق بعد الربط بالأمر php artisan academic:verify-links. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'كتالوج', icon: '📚' },
                                { name: 'شُعب', icon: '🏫' },
                                { name: 'ربط قديم', icon: '🔗' },
                                { name: 'تحقق', icon: '🔎' }
                            ],
                            prerequisites: [
                                'صلاحية إدارة الكتالوج (catalog.manage)',
                                'قائمة المقررات القديمة غير المربوطة'
                            ],
                            steps: [
                                'افتح «المقررات والشُّعب» وراجع المقررات والمستوى والنوع.',
                                'أضف مقرراً جديداً أو عدّل اسمه (بسبب مكتوب) أو سمّه لعام محدد.',
                                'في تبويب الشُّعب أضف الشُّعبة برمزها أو عطّلها.',
                                'اربط كل مقرر قديم بمقرر الكتالوج، ثم شغّل academic:verify-links.'
                            ],
                            outputs: [
                                'كتالوج مربوط بالمقررات القديمة',
                                'بنود مراجعة للمقررات غير المربوطة'
                            ],
                            governance: 'لا يُحذف أي مقرر قديم عند الربط؛ كل تعديل يُوثَّق في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-ACA-04',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'إصدار قواعد العام: إنشاؤه ونشره وسحبه وتصحيح الدرجات بعده',
                            badge: 'حساس',
                            badgeColor: 'rose',
                            role: 'رئيس قسم الدراسات والامتحانات',
                            targetSection: 'ac_rulesets',
                            targetAction: '',
                            targetLabel: 'فتح قواعد الأعوام ↗',
                            objective: 'أن يكون لكل عام إصدار واحد منشور، يمكن تصحيحه ما دامت النتائج لم تُعتمد نهائياً، وأن تُصحَّح الدرجات التي لا تناسب القواعد الجديدة.',
                            hint: 'مسار الإصدار: مسودة ← منشور ← مجمّد. نشر إصدار يسحب المنشور السابق إلى مسودة وينقل كشوف العام إليه. التجميد يتم تلقائياً عند الاعتماد المركزي للنتائج ولا يوجد زر له.',
                            warning: 'النشر يتطلب صلاحية النشر (rules.publish) ولا يُنشر إصدار لم ينجح فحصه. النشر لا يغيّر درجة ولا يحذفها، لكنه يعيد إلى الفروع الكشوف المعتمدة التي فيها درجات أعلى من الحد الجديد. الإصدار المجمّد لا يُسحب ولا يُعدَّل؛ أنشئ منه إصداراً جديداً، ويسري على الفروع التي لم تُعتمد نتائجها نهائياً. للفحص الدوري: php artisan rules:verify. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'نسخ/إنشاء', icon: '🧬' },
                                { name: 'تحرير', icon: '✏️' },
                                { name: 'فحص', icon: '🔎' },
                                { name: 'نشر', icon: '🚀' },
                                { name: 'تجميد', icon: '❄️' }
                            ],
                            prerequisites: [
                                'صلاحية rules.edit للإنشاء وrules.publish للنشر',
                                'عام دراسي له حزمة قواعد'
                            ],
                            steps: [
                                'افتح «قواعد الأعوام» واختر العام.',
                                'لتصحيح المنشور اضغط «سحب إلى مسودة» واكتب السبب، أو اضغط «إصدار جديد» لتعديل نسخة منه ويبقى المنشور سارياً حتى تنشرها.',
                                'عدّل المسودة في المحرر (SOP-ACA-05) ثم اضغط «تحقق» وعالج الأخطاء.',
                                'اضغط «نشر»، واقرأ أعداد الكشوف والدرجات والنتائج التي تتأثر، ثم أكّد.',
                                'راجع «درجات تحتاج تصحيحاً»: افتح الكشف من القائمة، والفرع يصحّح الدرجات المعلَّمة «أعلى من الحد» ثم يعتمد الكشف.',
                                'أعد حساب نتائج الفروع التي لم تُعتمد نهائياً.'
                            ],
                            outputs: [
                                'إصدار واحد منشور للعام',
                                'كشوف العام كلها على الإصدار الساري'
                            ],
                            governance: 'النشر والسحب موثّقان في سجل التدقيق، والإصدار المجمّد لا رجعة فيه إلا بإنشاء إصدار لاحق.'
                        },
                        {
                            code: 'SOP-ACA-05',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'تحرير قواعد المقررات لكل مستوى ونوع قيد (نظامي / انتساب)',
                            badge: 'حساس',
                            badgeColor: 'rose',
                            role: 'رئيس قسم الدراسات والامتحانات',
                            targetSection: 'ac_editor',
                            targetAction: '',
                            targetLabel: 'فتح محرر القواعد ↗',
                            objective: 'ضبط القواعد لكل مقرر ومستوى ونوع قيد: الدرجات العظمى والصغرى وحد الامتحان والرفع وسقف الدور الثاني.',
                            hint: 'القيم المبدئية في الحزم المزروعة مسودات، وكل افتراض فيها له بند مراجعة. الحد الأدنى للحاسوب والإنجليزية (32 أو 40) ونطاق الرفع يحددهما رئيس القسم لكل عام ولكل مقرر، ولا قيمة عامة ثابتة. الانتساب: لا أعمال سنة، وامتحان واحد في نهاية العام بكامل درجة المقرر؛ في الصفين الأول والثاني يكون امتحان الفصل الأول 0 وامتحان الفصل الثاني يساوي كبرى الامتحان، ولا يُنشر إصدار يخالف ذلك.',
                            warning: 'يُحرَّر الإصدار المسودة فقط. لا تكتفِ بالقيم المبدئية: راجعها وأغلق بنود المراجعة بملاحظة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'اختر إصداراً', icon: '🗂️' },
                                { name: 'صفوف القواعد', icon: '📋' },
                                { name: 'حفظ', icon: '💾' },
                                { name: 'فحص', icon: '🔎' }
                            ],
                            prerequisites: [
                                'إصدار بصفة مسودة',
                                'صلاحية تحرير القواعد (rules.edit)'
                            ],
                            steps: [
                                'افتح المحرر من الإصدار المسودة المطلوب.',
                                'عدّل صفوف القواعد حسب المستوى ونوع القيد (نظامي أو انتساب) واحفظ.',
                                'أضف أو احذف قاعدة عند الحاجة (في المسودة فقط).',
                                'خانات الدور الثاني الثلاث اختيارية، وتظهر من «عرض الحقول المتقدمة». إذا تُركت فارغة تُطبَّق قواعد الدور الأول. اقرأ «شرح خانات الدور الثاني» فوق الجدول قبل تعبئتها، واضبطها قبل فتح كشوف الدور الثاني.',
                                'شغّل الفحص ثم أغلق بنود المراجعة المرتبطة.',
                                'إذا رفض الفحص قاعدة انتساب بسبب امتحان الفصل الأول، فاجعله 0 واجعل امتحان الفصل الثاني يساوي كبرى الامتحان. لتصحيح كل قواعد الانتساب في عام دفعة واحدة يشغّل مهندس النظام الأمر php artisan rules:intisab-final-exam {العام} --reason=... --by=... فيُنشئ إصداراً مسودة جديداً يُراجع ويُنشر من المحرر.'
                            ],
                            outputs: [
                                'قواعد مقررات محدثة في مسودة',
                                'بنود مراجعة مغلقة'
                            ],
                            governance: 'كل حفظ للقواعد يُوثَّق؛ التعديل بعد النشر يتم بسحب الإصدار إلى مسودة أو بإصدار جديد.'
                        },
                        {
                            code: 'SOP-ACA-06',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'ضبط سياسة العام: الغياب والدور الثاني والإعادة والتقديرات',
                            badge: 'حساس',
                            badgeColor: 'rose',
                            role: 'رئيس قسم الدراسات والامتحانات',
                            targetSection: 'ac_editor',
                            targetAction: '',
                            targetLabel: 'فتح سياسة العام في المحرر ↗',
                            objective: 'تحديد سياسة العام في إصدار القواعد: حدود الغياب، معالجة الغياب بعذر، الدور الثاني والإعادة والملاحق، أدنى سن للانتساب، فئات التقديرات.',
                            hint: 'معالجة الغياب بعذر تُختار بين دور ثانٍ وامتحان خاص. طريقة احتساب أيام التظلم (appeals.day_counting) يختارها المستخدم لاحقاً ولا يفرض النظام قيمة افتراضية؛ القيمة المزروعة مسودة قابلة للتعديل. أدنى سن للانتساب يُضبط لكل عام.',
                            warning: 'السياسة جزء من الإصدار، فتُعدَّل في المسودة فقط وتصير ثابتة بالنشر. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'أقسام السياسة', icon: '⚙️' },
                                { name: 'قيم', icon: '🔢' },
                                { name: 'حفظ', icon: '💾' },
                                { name: 'فحص', icon: '🔎' }
                            ],
                            prerequisites: [
                                'إصدار مسودة',
                                'صلاحية rules.edit'
                            ],
                            steps: [
                                'افتح المحرر واختر قسم السياسة.',
                                'اضبط حدود الغياب ومعالجة الغياب بعذر والدور الثاني والإعادة والملاحق.',
                                'حدّد فئات التقديرات وطريقة احتساب أيام التظلم متى قرّرت.',
                                'احفظ ثم شغّل الفحص.'
                            ],
                            outputs: [
                                'سياسة عام مضبوطة في الإصدار'
                            ],
                            governance: 'لا تُنشر السياسة إلا مع الإصدار، وكل تعديل موثّق في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-ACA-07',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'محاكاة القواعد، والحالات المحفوظة، ومعاينة الأثر',
                            badge: 'مرجعي',
                            badgeColor: 'slate',
                            role: 'رئيس قسم الدراسات والامتحانات / مدير الامتحانات',
                            targetSection: 'ac_simulator',
                            targetAction: '',
                            targetLabel: 'فتح محاكاة القواعد ↗',
                            objective: 'تجربة إصدار قواعد على حالات افتراضية قبل نشره، وحفظ الحالات بأسماء لإعادة تشغيلها، ومعاينة أثر إصدار جديد على النتائج المخزنة.',
                            hint: 'المحاكاة والمعاينة لا تكتب أي شيء في الدرجات أو النتائج؛ تُحفظ الحالات المسماة فقط. معاينة الأثر تتطلب صلاحيتها الخاصة (rules.impact_preview) وتعمل متى توفّرت درجات مخزنة في وحدة الدرجات.',
                            warning: 'نتيجة المحاكاة تقدير حسب القواعد المختارة وليست قراراً رسمياً. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'اختر إصداراً', icon: '🗂️' },
                                { name: 'أدخل حالة', icon: '🧪' },
                                { name: 'نتيجة', icon: '📊' },
                                { name: 'معاينة أثر', icon: '🔍' }
                            ],
                            prerequisites: [
                                'صلاحية عرض القواعد (rules.view)',
                                'إصدار قواعد للمحاكاة'
                            ],
                            steps: [
                                'افتح «محاكاة القواعد» واختر الإصدار.',
                                'أدخل درجات الحالة وشغّل المحاكاة وراجع النتيجة.',
                                'احفظ الحالة باسم لإعادة تشغيلها لاحقاً (تحتاج صلاحية التحرير).',
                                'لمعاينة الأثر اختر الإصدار المقارَن به وشغّل المعاينة.'
                            ],
                            outputs: [
                                'نتيجة محاكاة',
                                'تقرير أثر دون أي كتابة'
                            ],
                            governance: 'المحاكاة لا تغيّر بيانات؛ الحالات المحفوظة فقط تُوثَّق.'
                        },
                        {
                            code: 'SOP-ACA-08',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'متابعة بنود المراجعة وإغلاقها',
                            badge: 'دوري',
                            badgeColor: 'indigo',
                            role: 'رئيس قسم الدراسات والامتحانات / مدير النظام',
                            targetSection: 'ac_subjects',
                            targetAction: '',
                            targetLabel: 'فتح بنود المراجعة ↗',
                            objective: 'متابعة النقص والافتراضات المسجلة (عام بلا تسمية، مقرر غير مربوط، فرع بلا رمز امتحاني، قيمة مبدئية في الحزم) وإغلاق كل بند بملاحظة.',
                            hint: 'تجد البنود في تبويب المراجعة داخل شاشة الكتالوج. تقرير سطر الأوامر: php artisan academic:review-report، ويمكن تشغيل academic:verify-links للتحقق من الروابط.',
                            warning: 'إغلاق البند يتطلب ملاحظة، وإغلاقه لا يغيّر القيمة المعنية؛ عدّل القيمة أولاً ثم أغلق البند. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'البنود', icon: '📝' },
                                { name: 'معالجة', icon: '🛠️' },
                                { name: 'ملاحظة', icon: '🗒️' },
                                { name: 'إغلاق', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية الكتالوج أو الأعوام أو رموز الفروع (حسب نوع البند)'
                            ],
                            steps: [
                                'افتح تبويب المراجعة وراجع البنود المفتوحة.',
                                'عالج سبب البند من شاشته (تسمية، ربط، رمز، قيمة).',
                                'اضغط حل البند واكتب الملاحظة.',
                                'شغّل academic:review-report للتأكد من خلو القائمة.'
                            ],
                            outputs: [
                                'بنود مغلقة بملاحظاتها',
                                'تقرير مراجعة'
                            ],
                            governance: 'لكل بند ملاحظة إغلاق موثّقة؛ لا يُحذف البند بل يُحفظ مغلقاً.'
                        },
                        {
                            code: 'SOP-ACA-09',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'تعيين الرموز الامتحانية للفروع (201 إلى 320)',
                            badge: 'دوري',
                            badgeColor: 'amber',
                            role: 'المدير العام / صاحب صلاحية رموز الفروع',
                            targetSection: 'branches_directory',
                            targetAction: '',
                            targetLabel: 'فتح دليل الفروع ↗',
                            objective: 'معرفة الفروع التي لا رمز امتحانياً لها وإسناد الرمز يدوياً حيث لم تتطابق الأسماء.',
                            hint: 'رُبطت الفروع المطابقة أسماؤها للجدول الرسمي مطابقة واحد لواحد فقط؛ وبقية الفروع تظهر عليها علامة «بلا رمز امتحاني» في دليل الفروع. الرمز بين 201 و320 ولا يتكرر، ولا يمس رمز الفرع الأصلي.',
                            warning: 'يتم الإسناد من لوحة «الرموز الامتحانية للفروع» أسفل دليل الفروع وتظهر لصاحب صلاحية branch_exam_codes.manage فقط، ويرفض الخادم الرمز المكرر أو الخارج عن النطاق. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'دليل الفروع', icon: '🏛️' },
                                { name: 'بلا رمز', icon: '⚠️' },
                                { name: 'إسناد', icon: '🔢' },
                                { name: 'توثيق', icon: '🗒️' }
                            ],
                            prerequisites: [
                                'صلاحية branch_exam_codes.manage',
                                'الرمز الرسمي للفرع'
                            ],
                            steps: [
                                'افتح دليل الفروع وابحث عن علامة «بلا رمز امتحاني».',
                                'تأكد من الرمز الرسمي للفرع (بين 201 و320 وغير مكرر).',
                                'اضغط «تعديل الرمز الامتحاني» أسفل دليل الفروع، ثم اكتب الرمز في صف الفرع (أو اضغط الاقتراح الرسمي إن ظهر) وأضف السبب إن لزم واضغط «حفظ».',
                                'تأكد من اختفاء العلامة وإغلاق بند المراجعة.'
                            ],
                            outputs: [
                                'فروع برموز امتحانية موثقة'
                            ],
                            governance: 'كل تغيير للرمز مسجل في سجل التدقيق (BRANCH_EXAM_CODE_CHANGED).'
                        },
                        {
                            code: 'SOP-ACA-10',
                            system: 'academic',
                            systemName: 'الأعوام والقواعد',
                            title: 'سجل القيد السنوي والتعبئة التاريخية لمرة واحدة',
                            badge: 'مرجعي',
                            badgeColor: 'slate',
                            role: 'مدير النظام / شؤون الطلاب',
                            targetSection: 'ac_enrollments',
                            targetAction: '',
                            targetLabel: 'فتح سجل القيد السنوي ↗',
                            objective: 'الاطلاع على قيد كل طالب في كل عام، وتشغيل التعبئة التاريخية لإنشاء السجلات المفقودة.',
                            hint: 'السجل للقراءة فقط من الشاشة. الأمر enrollments:backfill آمن التكرار ويُضيف صفوفاً فقط ولا يعدّل بيانات الطلاب؛ جرّبه أولاً بالخيار --dry-run. ربط الترقية السنوية بالسجل مُفعّل افتراضياً بقرار الإدارة (academic.enrollment_ledger_on_promotion) ويُطفأ بقيمة صريحة 0. التعبئة الليلية (01:30) تحتاج تشغيل المُجدول على الخادم.',
                            warning: 'لا تُفعّل مفتاح الترقية قبل قرار صريح من الإدارة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'عرض السجل', icon: '👥' },
                                { name: 'dry-run', icon: '🧪' },
                                { name: 'تعبئة', icon: '🧱' },
                                { name: 'مراجعة', icon: '🔎' }
                            ],
                            prerequisites: [
                                'صلاحية enrollments.view',
                                'وصول لسطر الأوامر في الخادم للتعبئة'
                            ],
                            steps: [
                                'افتح «سجل القيد السنوي» وصفّ بالعام أو الفرع أو الحالة.',
                                'راجع قائمة المراجعة للسجلات الناقصة.',
                                'شغّل php artisan enrollments:backfill --dry-run ثم enrollments:backfill بعد اعتماد العدد.',
                                'تحقق بتشغيل التعبئة مرة ثانية (يجب ألا تنشئ شيئاً).'
                            ],
                            outputs: [
                                'سجل قيد سنوي مكتمل'
                            ],
                            governance: 'التعبئة تُضيف ولا تحذف ولا تعدّل الطلاب؛ وأي تراجع يتم باستعادة النسخة الاحتياطية لا بحذف السجلات يدوياً.'
                        },
                        {
                            code: 'SOP-MRK-01',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'فتح وحدة رصد الدرجات (المدير العام فقط)',
                            badge: 'تشغيلي تقني',
                            badgeColor: 'rose',
                            role: 'المدير العام (super_admin)',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'معرفة أن الوحدة مغلقة افتراضياً وكيف تُفتح بعد قبول الإصدارة.',
                            hint: 'الوحدة مغلقة على جميع المستخدمين إلى أن يفتحها المدير العام بسبب مكتوب (5 أحرف على الأقل) يُسجَّل في التدقيق. لا تظهر مجموعة «رصد الدرجات والاعتماد» لغيره قبل الفتح؛ أما المدير العام فيراها وهي مغلقة ليجهّزها (منذ 2.18.5).',
                            warning: 'لا تفتح الوحدة قبل نجاح الاختبارات على نسخة من بيانات الإنتاج وقرار صريح من الإدارة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'الإغلاق', icon: '🔒' },
                                { name: 'قرار الإدارة', icon: '📝' },
                                { name: 'فتح بسبب', icon: '🔓' },
                                { name: 'تدقيق', icon: '🗒️' }
                            ],
                            prerequisites: [
                                'صلاحية المدير العام',
                                'نسخة احتياطية قبل النشر',
                                'قرار الإدارة بالفتح'
                            ],
                            steps: [
                                'تأكد من نشر الإصدارة وتنفيذ ترحيلاتها وأخذ النسخة الاحتياطية.',
                                'من القائمة الجانبية افتح «إعدادات النظام» ثم تبويب «وحدات النظام (فتح وإغلاق)» (يظهر للمدير العام فقط).',
                                'في صف «رصد الدرجات والاعتماد المرحلي» اضغط «فتح الوحدة»، فتظهر نافذة التأكيد.',
                                'اكتب سبب الفتح (5 أحرف على الأقل، وهو إلزامي) ثم اضغط «تأكيد التنفيذ»؛ تصبح الحالة «مفتوحة».',
                                'أعد تحميل لوحة التحكم وتأكد من ظهور مجموعة «رصد الدرجات والاعتماد» بحسب صلاحيات كل مستخدم.',
                                'للإغلاق مجدداً اضغط «إغلاق الوحدة» في الصف نفسه واكتب السبب ثم أكّد.'
                            ],
                            outputs: [
                                'وحدة مفتوحة بقرار موثق'
                            ],
                            governance: 'كل تغيير لحالة الوحدة مكتوب في سجل التدقيق مع الجهة والسبب.'
                        },
                        {
                            code: 'SOP-MRK-02',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'فتح كشف رصد وإدخال الدرجات',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'فتح كشف لمقرر وفترة رصد وإدخال الدرجات الخام بأمان.',
                            hint: 'يُفتح الكشف مرة واحدة لكل عام ومرحلة ومقرر وفترة ودور؛ فتحه مرة ثانية يعيد الكشف نفسه. الحد الأعلى لكل درجة من حزمة القواعد المنشورة، ولا يُقبل رقم يتجاوزه. الدرجة رقم صحيح، ولا تُقبل الكسور مثل 7.5، في الكشف والرصد بحسب الطالب وطلب فك الاعتماد (منذ 2.30.0). عند فتح الكشف تتزامن قائمة الطلاب تلقائياً مع القيد. إذا عدّل مستخدم آخر الخلية قبلك يُرفض الحفظ وتظهر القيمة الجديدة. حد الفترة الدورية في الصف الثالث يُحدَّد لكل مقرر ولكل عام في محرر القواعد (عمود «حد الفترة الدورية») ويُجمَّد على الكشف عند فتحه؛ وإلى أن يُحدَّد يُقيَّد الرصد بكبرى أعمال السنة. والمقرر المرتبط بقسم واحد تقتصر قائمة طلابه على طلاب ذلك القسم، أما المقرر بلا قسم فيشمل المستوى كاملاً.',
                            warning: 'لا تُعدَّل الخلايا إلا داخل فترة رصد مفتوحة لفرعك؛ وتظهر لافتة تبيّن حالة الفترة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'كشوف الرصد', icon: '📋' },
                                { name: 'فتح كشف', icon: '➕' },
                                { name: 'إدخال', icon: '✍️' },
                                { name: 'حفظ', icon: '💾' }
                            ],
                            prerequisites: [
                                'صلاحية marks.enter',
                                'حزمة قواعد منشورة للعام',
                                'فترة رصد مفتوحة للفرع'
                            ],
                            steps: [
                                'من القائمة الجانبية افتح «كشوف الرصد»، واختر من الفلاتر العام والمرحلة (والمقرر والفترة عند الحاجة)، ثم اضغط اسم المقرر لفتح كشفه. لكشف جديد اضغط «فتح كشف رصد». قائمة «المقرر» تعرض مقررات المرحلة المختارة فقط، فاختر المرحلة أولاً (منذ 2.19.1).',
                                'أدخل الدرجات في الخلايا؛ ويمكنك تغيير نمط الرصد: بحسب المقرر أو القسم أو الطالب.',
                                'للانتقال إلى كشف آخر استعمل الشريط أعلى الكشف (المرحلة، المقرر، فترة الرصد، الدور، والفرع للإدارة العامة) أو «المقرر التالي» و«المقرر السابق»؛ تُحفظ الدرجات قبل الانتقال. الفترة التي لم يُفتح لها كشف تظهر بجانبها «(لا كشوف)».',
                                'عمود «مجموع المقرر» يعرض مجموع الطالب في المقرر كله من كل الفترات المرصودة حتى الآن، من الدرجة العظمى للمقرر؛ مرّر المؤشر فوقه لترى أعمال السنة والامتحان.',
                                'طالب الانتساب لا يظهر في كشوف أعمال السنة ولا في كشف امتحان الفصل الأول؛ يظهر في كشف امتحان نهاية العام (امتحان الفصل الثاني، أو امتحان الدبلوم للصف الثالث) بكامل درجة المقرر.',
                                'إذا كان في الكشف طلاب نظام وطلاب انتساب يظهر تبويبان فوق الجدول: «طلاب النظام» و«طلاب الانتساب»، لكل منهما عدده ونسبة إنجازه وترقيمه من 1، و«الكشف كله» يعرض إنجاز الكشف بأكمله. الاعتماد واحد للكشف كله، وكشف المراجعة يطبع كل صفة في قسم مستقل.',
                                'الطلبة في الكشف مرتبون أبجدياً، وكشف المراجعة المطبوع بالترتيب نفسه، فيسهل البحث ومطابقة الكشف الورقي. إذا كان في الكشف طلبة وطالبات تظهر قائمة «الطلبة والطالبات»: اختر «الطلبة فقط» أو «الطالبات فقط» لعرض أحدهما؛ الاختيار للعرض فقط ولا يغيّر نسبة الإنجاز ولا الاعتماد. في الرصد المحجوب يُرتَّب الكشف بالرقم السري (منذ 2.24.0).',
                                'اضغط «حفظ»؛ وإن ظهرت رسالة تعارض فراجع القيمة الجديدة قبل إعادة الحفظ.',
                                'راجع لافتة الفترة أعلى الكشف للتأكد أن الفترة مفتوحة.'
                            ],
                            outputs: [
                                'كشف مسوّد بدرجات خام محفوظة'
                            ],
                            governance: 'كل حفظ يُسجَّل في سجل تدقيق محمي مع اسم المستخدم والقيمة قبل التعديل وبعده.'
                        },
                        {
                            code: 'SOP-MRK-03',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'الرصد بحسب الطالب، والغياب والغش',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'رصد درجات طالب في كل مقرراته وتسجيل الغياب أو الغش.',
                            hint: 'الغياب إما بعذر أو بدون عذر، والغش حالة مستقلة، وتُسجَّل على الخلية بدل الدرجة. عدّاد الغياب المانع يُحسب بأيام الغياب بدون عذر من سجل الحضور وليس بعدد المقررات الغائبة (قرار العميل M-2). موعد إغلاق الفترة والعدّ التنازلي أعلى الكشف بتوقيت ليبيا (منذ 2.45.2).',
                            warning: 'لا يُعتمد الكشف قبل أن يكون لكل طالب درجة أو حالة (غائب أو غش). الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'كشف', icon: '📋' },
                                { name: 'الطالب', icon: '🎓' },
                                { name: 'حالة', icon: '⚠️' },
                                { name: 'حفظ', icon: '💾' }
                            ],
                            prerequisites: [
                                'فترة رصد مفتوحة للفرع',
                                'صلاحية marks.enter'
                            ],
                            steps: [
                                'من الكشف اختر الطالب من قائمة الانتقال إلى طالب لفتح شاشة «الرصد بحسب الطالب».',
                                'تعرض الشاشة كل مقررات الطالب. المقرر الذي لم يُفتح كشفه في فترة مفتوحة يُفتح له الكشف تلقائياً، ويُضاف الطالب إلى الكشف المفتوح قبل قيده.',
                                'المقرر الذي لا تظهر له خانة يظهر في جدول أسفل الشاشة مع السبب (فترة مغلقة، أو كشف معتمد يحتاج فك اعتماد).',
                                'أدخل درجة كل مقرر، أو اختر «غائب بعذر» أو «غائب بدون عذر» أو «غش» للخلية.',
                                'راجع عدّاد الغياب (بالأيام) المعروض للطالب.',
                                'اضغط «حفظ».'
                            ],
                            outputs: [
                                'درجات وحالات طالب واحد محفوظة'
                            ],
                            governance: 'حالات الغياب والغش تُسجَّل في التدقيق كأي تعديل.'
                        },
                        {
                            code: 'SOP-MRK-04',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'الاعتماد النهائي للفرع وطباعة كشف المراجعة',
                            badge: 'دوري',
                            badgeColor: 'amber',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'اعتماد الكشف من الفرع بعد مراجعته مطبوعاً.',
                            hint: 'قبل الاعتماد اطبع كشف المراجعة (يحمل توقيعي رئيس القسم ومدير الفرع، وتُقرأ أسماؤهما من الخادم) وقارنه بأوراق الإجابة. بعد الاعتماد يُقفل الكشف كاملاً. يجوز لمن يملك الصلاحية في الإدارة العامة اعتماد كشف أي فرع (قرار M-1).',
                            warning: 'لا يمكن الاعتماد وفي الكشف خلايا ناقصة أو درجات بكسور؛ تظهر عند كل خانة بكسر رسالة لتصحيحها (منذ 2.30.1). ما بعد الاعتماد لا يُعدَّل إلا عبر طلب فك اعتماد خلية واحدة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'مراجعة', icon: '🔎' },
                                { name: 'طباعة', icon: '🖨️' },
                                { name: 'اعتماد', icon: '✅' },
                                { name: 'قفل', icon: '🔒' }
                            ],
                            prerequisites: [
                                'صلاحية marks.approve_branch',
                                'كل الخلايا مكتملة'
                            ],
                            steps: [
                                'افتح الكشف وأكمل أي نقص.',
                                'اضغط «طباعة كشف المراجعة» وراجعه وقّعه.',
                                'اضغط «اعتماد نهائي» وأكّد.',
                                'إن كان المقرر يحتاج اعتماداً مركزياً ينتقل الكشف إلى الطابور المركزي.'
                            ],
                            outputs: [
                                'كشف معتمد من الفرع ومقفل'
                            ],
                            governance: 'الاعتماد يُسجَّل باسم المعتمِد وتاريخه في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-MRK-05',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'الاعتماد المركزي وإعادة الكشف إلى الفرع',
                            badge: 'دوري',
                            badgeColor: 'amber',
                            role: 'رئيس قسم الدراسات والامتحانات / مدير الامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'اعتماد كشوف الفروع مركزياً أو إعادتها بسبب.',
                            hint: 'تظهر في شاشة «الاعتماد المركزي للدرجات» الكشوف المعتمدة من الفرع التي تحتاج اعتماداً مركزياً (امتحانات الفصل الثاني والدبلوم والدور الثاني). منذ 2.35.2: من أدخل درجة في كشف الدبلوم أو عدّلها لا يعتمده مركزياً، ويعتمده شخص آخر يملك الصلاحية. الإعادة إلى الفرع بسبب مكتوب إلزامي، ويُعيد الفرع التعديل ثم يعتمد من جديد.',
                            warning: 'الاعتماد المركزي نهائي؛ لا تعتمد قبل مراجعة الكشف المطبوع. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'طابور', icon: '📥' },
                                { name: 'عرض', icon: '👁️' },
                                { name: 'اعتماد', icon: '✅' },
                                { name: 'أو إعادة', icon: '↩️' }
                            ],
                            prerequisites: [
                                'صلاحية marks.approve_central'
                            ],
                            steps: [
                                'افتح «الاعتماد المركزي» وصفّ بالفرع أو المرحلة أو الفترة.',
                                'اضغط «عرض الكشف» وراجعه.',
                                'اضغط «اعتماد مركزي» وأكّد، أو «إعادة إلى الفرع» واكتب السبب.'
                            ],
                            outputs: [
                                'كشف معتمد مركزياً أو معاد بسبب'
                            ],
                            governance: 'الاعتماد والإعادة وسببها مسجلة في التدقيق.'
                        },
                        {
                            code: 'SOP-MRK-06',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'طلب فك اعتماد خلية واحدة والبتّ فيه وإعادة الاعتماد',
                            badge: 'عند الحاجة',
                            badgeColor: 'rose',
                            role: 'رئيس قسم الدراسة والامتحانات بالفرع (طلب) / مدير مكتب الدراسة والامتحانات (قرار)',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'تصحيح درجة واحدة في كشف معتمد دون فتح بقية الكشف.',
                            hint: 'يطلب الفرع فتح خلية واحدة بسبب، فيصدر رقم طلب بصيغة UR-السنة-الرقم؛ ويقرر مدير مكتب الدراسة والامتحانات بالقبول أو الرفض فيصدر رقم قرار AD-السنة-الرقم. بعد تعديل الخلية يُعاد اعتماد الكشف (إعادة اعتماد). الخلية المأذون بفتحها تبقى قابلة للتعديل وإعادة الاعتماد حتى بعد إغلاق فترة الرصد، وتبقى بقية خلايا الكشف مقفلة، ويُسجَّل كل استعمال لذلك في التدقيق.',
                            warning: 'لا تُفتح إلا الخلية المطلوبة، ولا يُعدَّل شيء قبل صدور القرار. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'طلب UR', icon: '📨' },
                                { name: 'قرار AD', icon: '⚖️' },
                                { name: 'تعديل', icon: '✍️' },
                                { name: 'إعادة اعتماد', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية marks.unlock_request للطلب',
                                'صلاحية marks.unlock_decide للبتّ'
                            ],
                            steps: [
                                'من الكشف المعتمد اضغط «طلب فك اعتماد» على الخانة واكتب السبب.',
                                'يفتح مدير مكتب الدراسة والامتحانات «طلبات فك الاعتماد» ويقبل الطلب أو يرفضه.',
                                'عند القبول عدّل الخلية المفتوحة وحدها واحفظ.',
                                'اضغط «إعادة الاعتماد» في الكشف.'
                            ],
                            outputs: [
                                'خلية مصححة وكشف معاد اعتماده'
                            ],
                            governance: 'الطلب والقرار والتعديل وإعادة الاعتماد تظهر كلها في سجل الخلية.'
                        },
                        {
                            code: 'SOP-MRK-07',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'أرقام الجلوس والأرقام السرية',
                            badge: 'دوري',
                            badgeColor: 'teal',
                            role: 'مسؤول امتحانات الفرع / الإدارة العامة',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'توليد أرقام الجلوس وإدارة الأرقام السرية.',
                            hint: 'يولّد الفرع أرقام جلوسه من نمط يتضمن رمزه الامتحاني، ولا يمكن التوليد لفرع بلا رمز امتحاني (تظهر رسالة واضحة فيُسند الرمز أولاً من دليل الفروع). أرقام الدبلوم تُولَّد مركزياً، ولا تُعطى لطلبة الفروع التجريبية (منذ 2.35.1). كشوف الفصول والفترات تعرض رقم الفرع، وكشوف الدبلوم تعرض رقم الدبلوم بعد إرساله إلى الفرع. الأرقام السرية تديرها الإدارة العامة فقط وتبقى مخفية عن الفروع.',
                            warning: 'لا يُعاد توليد الأرقام بعد توزيعها دون قرار. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'نمط', icon: '🧩' },
                                { name: 'توليد', icon: '🔢' },
                                { name: 'إرسال', icon: '📤' },
                                { name: 'سرّي', icon: '🕶️' }
                            ],
                            prerequisites: [
                                'صلاحية marks.seats_branch أو marks.seats_central',
                                'للأرقام السرية: marks.confidential_manage'
                            ],
                            steps: [
                                'افتح «أرقام الجلوس» واختر المرحلة والفرع ثم اضغط توليد.',
                                'إن ظهرت رسالة عدم وجود رمز امتحاني للفرع فأسنده من دليل الفروع ثم أعد المحاولة.',
                                'للأرقام السرية افتح «الأرقام السرية» (الإدارة العامة فقط).'
                            ],
                            outputs: [
                                'أرقام جلوس مولّدة',
                                'أرقام سرية محفوظة'
                            ],
                            governance: 'توليد الأرقام وتعديلها مسجل في التدقيق.'
                        },
                        {
                            code: 'SOP-MRK-08',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'قراءة الدرجات القديمة',
                            badge: 'مرجعي',
                            badgeColor: 'slate',
                            role: 'مدير النظام / شؤون الطلاب',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'الاطلاع على درجات الأعوام السابقة المسجلة قبل الوحدة الجديدة.',
                            hint: 'الدرجات القديمة في الجداول القديمة للقراءة فقط ولا تُنقل ولا تُعدَّل، وتبقى كما هي. تُعرض في شاشة «الدرجات القديمة (للقراءة)» التي تظهر في القائمة الجانبية ضمن «رصد الدرجات والاعتماد» عند فتح الوحدة، وتحمل تنبيه «للقراءة فقط».',
                            warning: 'لا يُحاول أحد تعديل الدرجات القديمة من الوحدة الجديدة؛ فهي غير مرتبطة بالكشوف الجديدة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'عام', icon: '📅' },
                                { name: 'قراءة', icon: '👁️' },
                                { name: 'مقارنة', icon: '🔎' }
                            ],
                            prerequisites: [
                                'صلاحية marks.view'
                            ],
                            steps: [
                                'افتح «الدرجات القديمة (للقراءة)» من القائمة الجانبية.',
                                'اختر العام الدراسي من القائمة؛ يظهر بجانب كل عام نظامه (قديم أو جديد).',
                                'مستخدم الإدارة العامة يختار الفرع أو «كل الفروع»، أما مستخدم الفرع فيُثبَّت على فرعه.',
                                'تصفّح الجدول بصفحاته؛ العرض للقراءة فقط ولا يوجد فيه أي زر تعديل.'
                            ],
                            outputs: [
                                'اطلاع دون أي تعديل'
                            ],
                            governance: 'القراءة فقط؛ لا كتابة في الجداول القديمة.'
                        },
                        {
                            code: 'SOP-MRK-09',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'عرض سجل الخلية (التدقيق)',
                            badge: 'مرجعي',
                            badgeColor: 'slate',
                            role: 'رئيس قسم الدراسات والامتحانات / المدير العام',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'معرفة من عدّل أي درجة ومتى وبأي قيمة.',
                            hint: 'يظهر زر «سجل الخانة» في الكشف لمن يملك صلاحية عرض سجل التدقيق فقط، ويعرض الأحداث بالترتيب مع الفاعل والقيمة قبل التعديل وبعده والسبب ورقم الطلب إن وُجد. السجل محمي من العبث. يطّلع مدير الفرع على سجل تدقيق درجات فرعه فقط، ولا يرى سجل أي فرع آخر.',
                            warning: 'السجل للقراءة فقط ولا يمكن حذف أو تعديل أي حدث فيه. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'الكشف', icon: '📋' },
                                { name: 'الخلية', icon: '🔍' },
                                { name: 'السجل', icon: '🗒️' }
                            ],
                            prerequisites: [
                                'صلاحية marks.audit_view'
                            ],
                            steps: [
                                'افتح الكشف واضغط «سجل الخانة» في صف الخانة المطلوبة.',
                                'راجع الأحداث: من غيّر ومتى والقيمتين قبل وبعد.',
                                'أغلق النافذة.'
                            ],
                            outputs: [
                                'تاريخ كامل للخلية'
                            ],
                            governance: 'لا أحد يحذف السجل؛ والتاريخ المحمي هو المرجع عند أي نزاع.'
                        },
                        {
                            code: 'SOP-RES-01',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'فتح وحدة النتائج والترفيع (المدير العام فقط)',
                            badge: 'تشغيلي تقني',
                            badgeColor: 'rose',
                            role: 'المدير العام (super_admin)',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'معرفة أن الوحدة مغلقة افتراضياً وكيف تُفتح بعد قبول الإصدارة.',
                            hint: 'الوحدة مغلقة على جميع المستخدمين إلى أن يفتحها المدير العام بسبب مكتوب (5 أحرف على الأقل) يُسجَّل في التدقيق. لا تظهر مجموعة «النتائج والترفيع» لغير المدير العام قبل الفتح (هو يراها وهي مغلقة ليجهّزها). الترفيع السنوي القديم متوقف نهائياً، فلا يُرفّع أي طالب قبل فتح هذه الوحدة.',
                            warning: 'لا تفتح الوحدة قبل نجاح الاختبارات على نسخة من بيانات الإنتاج وقرار صريح من الإدارة، ولا قبل أن تكون وحدة رصد الدرجات مفتوحة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'الإغلاق', icon: '🔒' },
                                { name: 'قرار الإدارة', icon: '📝' },
                                { name: 'فتح بسبب', icon: '🔓' },
                                { name: 'تدقيق', icon: '🗒️' }
                            ],
                            prerequisites: [
                                'صلاحية المدير العام',
                                'نسخة احتياطية قبل النشر',
                                'قرار الإدارة بالفتح'
                            ],
                            steps: [
                                'تأكد من نشر الإصدارة وتنفيذ ترحيلاتها وأخذ النسخة الاحتياطية.',
                                'من القائمة الجانبية افتح «إعدادات النظام» ثم تبويب «وحدات النظام (فتح وإغلاق)» (يظهر للمدير العام فقط).',
                                'في صف «النتائج والترحيل السنوي» اضغط «فتح الوحدة»، فتظهر نافذة التأكيد.',
                                'اكتب سبب الفتح (5 أحرف على الأقل، وهو إلزامي) ثم اضغط «تأكيد التنفيذ»؛ تصبح الحالة «مفتوحة».',
                                'أعد تحميل لوحة التحكم وتأكد من ظهور مجموعة «النتائج والترفيع» بحسب صلاحيات كل مستخدم.',
                                'للإغلاق مجدداً اضغط «إغلاق الوحدة» في الصف نفسه واكتب السبب ثم أكّد.'
                            ],
                            outputs: [
                                'وحدة مفتوحة بقرار موثق'
                            ],
                            governance: 'كل تغيير لحالة الوحدة مكتوب في سجل التدقيق مع الجهة والسبب.'
                        },
                        {
                            code: 'SOP-RES-02',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'حساب النتائج من الدرجات المعتمدة',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'إصدار نتيجة كل طالب في الدور المطلوب من الدرجات المعتمدة فقط وفق حزمة قواعد العام.',
                            hint: 'لا تقبل أي شاشة إدخال نتيجة يدوياً: تُحسب النتيجة من الدرجات المعتمدة عبر محرك القواعد. الطالب الذي لديه خلية غير معتمدة أو ناقصة لا تُخزَّن له نتيجة نهائية ويظهر ضمن غير المكتملين إلى أن تكتمل كشوفه. تتحدد النتيجة بحزمة قواعد العام المنشورة.',
                            warning: 'لا تُعدَّل نتيجة بعد حسابها إلا بإعادة احتساب معتمدة مركزياً أو بمسار التظلم. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'درجات معتمدة', icon: '✅' },
                                { name: 'حساب', icon: '🧮' },
                                { name: 'مراجعة', icon: '🔎' },
                                { name: 'نتائج مخزنة', icon: '📊' }
                            ],
                            prerequisites: [
                                'صلاحية results.compute',
                                'كشوف الدور معتمدة'
                            ],
                            steps: [
                                'افتح «النتائج» من مجموعة «النتائج والترفيع».',
                                'اختر العام والفرع والدور واضغط «حساب النتائج».',
                                'راجع قائمة غير المكتملين وأكمل اعتماد كشوفهم من «كشوف الرصد» ثم أعد الحساب.',
                                'افتح تفصيل أي طالب للاطلاع على نتيجة كل مادة وسبب الحالة.'
                            ],
                            outputs: [
                                'نتائج محسوبة ومخزنة لكل طالب مكتمل'
                            ],
                            governance: 'الحساب من الدرجات المعتمدة فقط ولا كتابة يدوية للنتيجة؛ وكل حساب مسجل في التدقيق.'
                        },
                        {
                            code: 'SOP-RES-03',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'تحديد من يؤدي الدور الثاني أو الاستثنائي أو الملحق',
                            badge: 'موسمي',
                            badgeColor: 'amber',
                            role: 'مسؤول امتحانات الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'اقتراح الطلاب الذين يؤدون الدور الثاني أو الامتحان الاستثنائي أو الملحق من النتائج المخزنة وتأكيدهم.',
                            hint: 'تأتي المقترحات من النتائج المخزنة وسياسة العام، والتأكيد لا يغيّر إلا حالة الإسناد. في المادة المُعادة يصبح المجموع أعمال الفصل + درجة امتحان الدور الثاني (M-13)، ويبقى امتحان الدور الأول محفوظاً ويظهر بوصفه مستبعداً من المجموع.',
                            warning: 'لا تؤكد إسناداً قبل مراجعة حالات الغياب بعذر وفق سياسة العام. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'نتائج الدور الأول', icon: '📊' },
                                { name: 'اقتراح', icon: '💡' },
                                { name: 'تأكيد', icon: '✅' },
                                { name: 'رصد الدور', icon: '🧮' }
                            ],
                            prerequisites: [
                                'صلاحية results.compute',
                                'نتائج الدور الأول محسوبة'
                            ],
                            steps: [
                                'افتح «الدور الثاني» من مجموعة «النتائج والترفيع».',
                                'اختر العام والدور واضغط «اقتراح» لتظهر قائمة المقترحين.',
                                'راجع القائمة واستبعد من لا ينطبق عليه الإسناد.',
                                'اضغط «تأكيد» لتثبيت الإسناد، ثم ارصد درجات الدور من «كشوف الرصد».'
                            ],
                            outputs: [
                                'إسناد مؤكد لكل طالب ومادة'
                            ],
                            governance: 'الإسناد لا يعدّل أي درجة، وامتحان الدور الأول المستبعد يبقى محفوظاً.'
                        },
                        {
                            code: 'SOP-RES-04',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'طلب إصدار النتائج والاعتماد المركزي والإعلان',
                            badge: 'موسمي',
                            badgeColor: 'emerald',
                            role: 'مدير الفرع / رئيس قسم الدراسات والامتحانات / مدير الامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'نقل نتائج دور من الفرع إلى الاعتماد المركزي ثم إعلانها للطلاب.',
                            hint: 'الحالات بالترتيب: لم تُرسل ← جاهزة من الفرع (مبدئية) ← معتمدة مركزياً ← معلنة. يطلب الفرع الإصدار بعد اعتماد كل الكشوف واكتمال نتائج الطلاب، ويعتمد مستخدم الإدارة العامة فقط (M-14)، ثم يعلن الفرع. تُخزَّن مهلة التظلم عند الإعلان وتُحسب بإحدى ثلاث طرق في سياسة العام: يوم الإعلان هو اليوم الأول، أو اليوم التالي، أو أيام العمل. إذا تغيرت درجة بعد الإعلان يُفتح الإعلان من جديد، فيرسله الفرع مرة ثانية ويصدر له قرار اعتماد جديد (منذ 2.45.1).',
                            warning: 'لا يعتمد مستخدم مرتبط بفرع اعتماداً مركزياً ولو كان يملك الصلاحية. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'طلب الفرع', icon: '📤' },
                                { name: 'اعتماد مركزي', icon: '🏛️' },
                                { name: 'إعلان', icon: '📣' },
                                { name: 'مهلة التظلم', icon: '⏳' }
                            ],
                            prerequisites: [
                                'صلاحية results.request_release للفرع',
                                'صلاحية results.approve_release للإدارة العامة',
                                'صلاحية results.announce للإعلان'
                            ],
                            steps: [
                                'من «إعلان النتائج» اختر الدور واضغط «إرسال النتائج للاعتماد المركزي» (الفرع).',
                                'من «الاعتماد المركزي للنتائج» راجع الطلب واعتمده (الإدارة العامة فقط)؛ يصدر قرار مرقم.',
                                'عُد إلى «إعلان النتائج» واضغط «إعلان النتائج وبدء مهلة الطعون» (الفرع)؛ تظهر مهلة التظلم المحسوبة.',
                                'بعد الإعلان تعمل الكشوف وقوائم الناجحين والراسبين وفق الحالة.'
                            ],
                            outputs: [
                                'نتائج معلنة ومهلة تظلم محددة'
                            ],
                            governance: 'كل انتقال حالة في معاملة واحدة مع سجل تدقيق، ولا يُفتح إعلان صدر إلا إذا تغيرت درجة بعده.'
                        },
                        {
                            code: 'SOP-RES-05',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'التظلمات: تقديم ومراجعة وتقرير وقرار',
                            badge: 'موسمي',
                            badgeColor: 'violet',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'معالجة تظلم على نتيجة معلنة من التقديم حتى القرار المركزي.',
                            hint: 'يُقدَّم التظلم بعد إعلان نتائج الدور وقبل انتهاء المهلة المخزنة وضمن الحد الأقصى للمواد، ويأخذ رقماً بصيغة AP-السنة-الرقم؛ وتشمل التظلمات الدور الأول والثاني والاستثنائي والملحق (M-17). يراجع الفرع كل مادة بمقارنات ويرفع تقريراً مفصلاً، وتبتّ الإدارة العامة. التصحيح لا يعدّل الدرجة مباشرة بل يفتح طلب فك اعتماد خلية واحدة في وحدة الدرجات، وبعد التعديل وإعادة الاعتماد تُحسب نتيجة الطالب من جديد.',
                            warning: 'لا يُقبل التظلم بعد انتهاء المهلة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'تقديم', icon: '📝' },
                                { name: 'مراجعة الفرع', icon: '🔎' },
                                { name: 'تقرير', icon: '📄' },
                                { name: 'قرار مركزي', icon: '⚖️' },
                                { name: 'تصحيح خلية', icon: '🔓' }
                            ],
                            prerequisites: [
                                'صلاحية appeals.file للتقديم',
                                'صلاحية appeals.review للمراجعة',
                                'صلاحية appeals.decide للقرار'
                            ],
                            steps: [
                                'افتح «التظلمات» وقدّم تظلماً باختيار الطالب والمواد وكتابة السبب.',
                                'يفتح الفرع التظلم ويسجل مقارنات كل مادة ونتيجتها (تأكيد أو تصحيح).',
                                'يرفع الفرع التقرير المفصل إلى الإدارة العامة.',
                                'تقرر الإدارة العامة؛ وعند التصحيح يُنشأ طلب فتح خلية واحدة.',
                                'بعد تعديل الخلية وإعادة اعتماد الكشف تُحسب نتيجة الطالب من جديد. إن كان الكشف يحتاج اعتماداً مركزياً (امتحانات آخر العام والدور الثاني) فالحساب يتم عند اعتماده المركزي، وتبقى النتيجة المعلنة معتمدة.',
                                'منذ 2.25.1: تصحيح الدور الأول يعيد أيضاً حساب الدور الثاني والنتيجة النهائية لمن دخله. ولنتائج صُحّحت قبل هذا الإصدار وبقيت «تحتاج إعادة احتساب»: php artisan results:recompute-corrections --dry-run ثم --by=<رقم المدير العام>.',
                                'منذ 2.25.2: إذا نجح الطالب في الدور الأول بعد التصحيح تُلغى إحالته إلى الدور الثاني، وتصبح نتيجته النهائية نتيجة الدور الأول. نتيجة الدور الثاني لا تُحذف وتبقى سجلاً لما جلس له. الأمر نفسه يعالج من صُحّح قبل هذا الإصدار.'
                            ],
                            outputs: [
                                'قرار تظلم مرقم ونتيجة محدّثة عند التصحيح'
                            ],
                            governance: 'لا تعديل مباشر للدرجة؛ كل خطوة في معاملة واحدة مع سجل تدقيق.'
                        },
                        {
                            code: 'SOP-RES-06',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'الترفيع السنوي: معاينة وتنفيذ ومطابقة وتراجع وتجديد الانتساب',
                            badge: 'سنوي',
                            badgeColor: 'rose',
                            role: 'مدير الفرع / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'ترفيع طلاب فرع إلى العام الجديد بأمان مع إمكانية المطابقة والتراجع، وتأكيد تجديد قيد المنتسبين.',
                            hint: 'تعرض شاشة «الترفيع السنوي وتجديد الانتساب» معاينة لا تكتب شيئاً ثم خطة للفرع. لا يبدأ التنفيذ دون نسخة احتياطية موثقة ومتحقق منها لا يزيد عمرها على 24 ساعة وملاحظات القرار، ويمكن إيقافه واستئنافه. بعد التنفيذ يعرض تقرير المطابقة المنقولين والمعيدين والمتخرجين والمحجوبين والأخطاء وأي اختلاف. التراجع يُبطل (ولا يحذف) قيود العام الجديد التي أنشأها التشغيل نفسه فقط ويعيد حالات القيد القديمة، ويُرفض متى بدأ العمل في العام الجديد وتُستعاد النسخة الاحتياطية عندها. قيد المنتسب يُكتب بحالة «مبدئي» حتى التأكيد؛ تُحسب مهلة التأكيد من بداية فترة التسجيل للعام الجديد مضافاً إليها أيام سياسة العام بتاريخ واحد لكل الفروع (M-23)، فإن لم يكن لتلك الفترة تاريخ بداية لا ينقطع أحد تلقائياً وتعرض القائمة تحذيراً، ويؤكد التجديد الفرع كما يجوز للإدارة العامة تأكيده لأي فرع (M-24)، وبعد المهلة يصبح غير المؤكَّد منقطعاً عبر الأمر results:close-intisab-renewals.',
                            warning: 'خذ نسخة احتياطية حديثة قبل البدء. لا يُستخدم التراجع بعد بدء العمل في العام الجديد، بل تُستعاد النسخة. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'معاينة', icon: '🧪' },
                                { name: 'خطة', icon: '🗂️' },
                                { name: 'تنفيذ', icon: '▶️' },
                                { name: 'مطابقة', icon: '⚖️' },
                                { name: 'تجديد الانتساب', icon: '🔁' }
                            ],
                            prerequisites: [
                                'صلاحية rollover.plan للمعاينة والخطة',
                                'صلاحية rollover.run للتنفيذ',
                                'صلاحية rollover.override للتراجع',
                                'نسخة احتياطية موثقة حديثة',
                                'النتائج معتمدة مركزياً'
                            ],
                            steps: [
                                'افتح «الترفيع السنوي وتجديد الانتساب» واختر الفرع والعام الجديد وراجع المعاينة وقائمة المحجوبين.',
                                'أنشئ الخطة ثم اكتب ملاحظات القرار واضغط «بدء التنفيذ».',
                                'تابع التقدم، وأوقف أو استأنف عند الحاجة.',
                                'افتح تقرير المطابقة وتأكد من توازن الأرقام وخلوه من الاختلافات.',
                                'عند الضرورة وقبل بدء العمل في العام الجديد استخدم «تراجع» مع سبب.',
                                'في بطاقة تجديد الانتساب أكّد قيود المنتسبين المبدئية خلال المهلة.'
                            ],
                            outputs: [
                                'قيود العام الجديد وتقرير مطابقة',
                                'قيود منتسبين مؤكدة'
                            ],
                            governance: 'لا حذف: التراجع إبطال لما أنشأه التشغيل فقط، وكل خطوة مدقّقة.'
                        },
                        {
                            code: 'SOP-RES-07',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'إغلاق العام الدراسي وإعادة فتحه',
                            badge: 'سنوي',
                            badgeColor: 'slate',
                            role: 'رئيس قسم الدراسات والامتحانات / المدير العام',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'إغلاق العام بعد اكتمال الترفيع وإعادة فتحه عند الضرورة.',
                            hint: 'يتطلب الإغلاق ترفيع كل الفروع أو قراراً مركزياً يسمّي الفروع المستثناة، ويصدر قرار مرقم. إعادة الفتح تعيد العام إلى حالة «نشط»، ولا يُسمح إلا بعام نشط واحد (M-15)؛ فإن وُجد عام نشط آخر يُرفض الفتح وعليك إغلاق العام الحالي أولاً.',
                            warning: 'إعادة فتح عام مغلق إجراء استثنائي يستلزم سبباً مكتوباً. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'فحص الفروع', icon: '🔎' },
                                { name: 'إغلاق بقرار', icon: '🔒' },
                                { name: 'إعادة فتح', icon: '🔓' }
                            ],
                            prerequisites: [
                                'صلاحية year.close',
                                'ترفيع الفروع أو قرار مركزي بالاستثناءات'
                            ],
                            steps: [
                                'افتح «الترفيع السنوي وتجديد الانتساب» وصندوق إغلاق العام.',
                                'راجع حالة الفروع واختر أساس الإغلاق واكتب السبب ثم أكّد.',
                                'لإعادة الفتح اكتب السبب ثم أكّد (بشرط ألا يوجد عام نشط آخر).'
                            ],
                            outputs: [
                                'عام مغلق بقرار مرقم أو عام معاد فتحه'
                            ],
                            governance: 'لا يُحذف شيء؛ وإعادة الفتح حدث جديد لا تعديل لحدث الإغلاق.'
                        },
                        {
                            code: 'SOP-RES-08',
                            system: 'results',
                            systemName: 'النتائج والترفيع',
                            title: 'تغيير القيد: سنة استثنائية وإيقاف واستئناف وسحب ملف وتغيير صفة القيد',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مسؤول التسجيل بالفرع / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'رفع طلب تغيير قيد طالب واعتماده مركزياً وتنفيذه.',
                            hint: 'تشمل الطلبات السنة الاستثنائية والإيقاف والاستئناف وسحب الملف وتغيير الصفة (نظامي / انتساب) للعام القادم، وتظهر اقتراحات تلقائية عند رسوب أو انقطاع عامين متتاليين. يرفع الفرع الطلب وتقرره الإدارة العامة بقرار مرقم ثم يُنفَّذ بخطوة «تنفيذ» منفصلة، ولا يتغير سجل القيد قبلها؛ ويُنفَّذ الإيقاف بصلاحية مسؤول امتحانات الفرع.',
                            warning: 'لا يتغير شيء في سجل القيد قبل خطوة التنفيذ، ولا تُعدَّل صفة قيد عام قديم. الرجوع عند اللزوم: استعادة نسخة PREDEPLOY الاحتياطية وفق docs/ops/restore-runbook.md، ولا يُستخدم php artisan migrate:rollback أبداً.',
                            visualFlow: [
                                { name: 'طلب الفرع', icon: '📤' },
                                { name: 'قرار مركزي', icon: '⚖️' },
                                { name: 'تنفيذ', icon: '▶️' }
                            ],
                            prerequisites: [
                                'صلاحية enrollment_changes.request للرفع',
                                'صلاحية enrollment_changes.decide للقرار'
                            ],
                            steps: [
                                'افتح «تغيير القيد» واختر نوع الطلب والطالب واكتب السبب.',
                                'ترفع الطلب ويقرره المختص في الإدارة العامة.',
                                'بعد الاعتماد اضغط «تنفيذ» ليُطبَّق التغيير في سجل القيد.'
                            ],
                            outputs: [
                                'طلب مقرَّر ومنفَّذ بقرار مرقم'
                            ],
                            governance: 'التنفيذ يكتب عبر سجل القيد فقط ولا يحذف قيداً قديماً.'
                        },
                        {
                            code: 'SOP-IMP-01',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'استعمال قوالب الاستيراد الرسمية ورفع الملف',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'تنزيل القالب الرسمي وتعبئته ورفعه كدفعة استيراد.',
                            hint: 'أعدّ ملف الطلبة أولاً ثم القيود ثم الدرجات.',
                            warning: 'لا يُكتب شيء في سجلات الطلبة عند الرفع؛ الملف الأصلي يُحفظ كما هو ولا يُحذف، ويُنزَّل من تفاصيل الدفعة بزر «تنزيل الملف الأصلي» وكل تنزيل يُسجَّل في التدقيق (منذ 2.24.0). الأرقام الطويلة تُكتب نصاً حتى لا يفقد Excel أصفارها.',
                            visualFlow: [
                                { name: 'تنزيل القالب', icon: '📥' },
                                { name: 'رفع الملف', icon: '📤' },
                                { name: 'تحويل وتحقق', icon: '🔎' }
                            ],
                            prerequisites: [
                                'صلاحية import.upload',
                                'وحدة «استيراد السجلات التاريخية» مفتوحة من المدير العام'
                            ],
                            steps: [
                                'افتح «استيراد السجلات التاريخية» ثم «القوالب الرسمية» ونزّل قالب النوع المطلوب.',
                                'عبّئ الملف دون تغيير رؤوس الأعمدة، وابقِ الأرقام الدراسية والوطنية نصاً.',
                                'ارفع الملف من «رفع ملف»؛ الملفات الكبيرة تُوضع في مجلد الوارد على الخادم وتُختار بالاسم.',
                                'انتظر انتهاء التحويل والتحقق أو شغّل الأمر على الخادم للدفعات الكبيرة.'
                            ],
                            outputs: [
                                'دفعة بحالة «تم التحقق» أو تقرير أخطاء'
                            ],
                            governance: 'كل دفعة وملفها الأصلي محفوظان للأرشيف ولا يُحذفان.'
                        },
                        {
                            code: 'SOP-IMP-02',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'تصحيح جداول الرموز وفجوات جدول الأعوام',
                            badge: 'عند الحاجة',
                            badgeColor: 'amber',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'إضافة أو تعديل رمز معهد أو مقرر أو صفة قيد أو عام بسبب مكتوب.',
                            hint: 'الفجوات في جدول الأعوام تُصحَّح قبل أول استيراد.',
                            warning: 'كل تعديل يُدقَّق بالقيمة القديمة والجديدة والسبب، ولا يوجد حذف: السطر المستعمل يُعطَّل فقط. رمز غير مربوط يمنع الدفعة ولا يُخمَّن.',
                            visualFlow: [
                                { name: 'فتح جدول الرموز', icon: '🗂️' },
                                { name: 'تعديل بسبب', icon: '✍️' },
                                { name: 'إعادة التحقق', icon: '🔁' }
                            ],
                            prerequisites: [
                                'صلاحية import.codes.manage'
                            ],
                            steps: [
                                'افتح «جداول الرموز» واختر النوع.',
                                'أضف السطر الناقص أو عدّل الخاطئ واكتب سبب التغيير.',
                                'ارفع الملف المصحّح أو أعد التحقق ليختفي خطأ «رمز غير معروف».',
                                'راجع أن الأعوام الهجرية والميلادية في جدول الأعوام مطابقة قبل أول دفعة.'
                            ],
                            outputs: [
                                'جدول رموز مصحَّح ومدقَّق'
                            ],
                            governance: 'لا حذف لسطر رمز؛ التعطيل فقط مع بقاء أثره في الدفعات السابقة.'
                        },
                        {
                            code: 'SOP-IMP-03',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'مراجعة الدفعة والاعتماد الفني',
                            badge: 'لكل دفعة',
                            badgeColor: 'emerald',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'مراجعة الأخطاء والتحذيرات وحسم المطابقات واعتماد الدفعة للتنفيذ.',
                            hint: 'الاعتماد من مستخدم مركزي غير الذي رفع الملف.',
                            warning: 'الاعتماد لا يكتب بيانات حية؛ التنفيذ إجراء صريح منفصل. لا يُعتمد مع خطأ حاجب أو مطابقة معلقة، ويلزم إقرار التحذيرات ونسخة احتياطية حديثة. تحذير «مقررات خارج حزمة القواعد» يعني درجة لمقرر ليس في قواعد مرحلة الطالب في ذلك العام، ولا يُفحص سقفها: راجع رمز المقرر والمرحلة قبل الإقرار (منذ 2.24.0).',
                            visualFlow: [
                                { name: 'تقرير الأخطاء', icon: '📋' },
                                { name: 'حسم المطابقات', icon: '👥' },
                                { name: 'اعتماد', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحيتا import.matches.resolve وimport.approve',
                                'نسخة احتياطية موثّقة عمرها أقل من ساعة'
                            ],
                            steps: [
                                'نزّل «تقرير الأخطاء والتحذيرات» وصحّح الملف وأعد رفعه حتى لا يبقى خطأ حاجب.',
                                'في «المطابقات» اختر لكل صف: ربط بطالب موجود أو إنشاء جديد أو تجاوز، وحدد لكل حقل الإبقاء أو الاستبدال.',
                                'اقرأ «ملخص المراجعة الفنية» واختر وضع النتيجة لكل عام.',
                                'اكتب ملاحظة الاعتماد واضغط «اعتماد الدفعة»، أو «رفض الدفعة» بسبب مكتوب.'
                            ],
                            outputs: [
                                'دفعة معتمدة أو مرفوضة بسبب'
                            ],
                            governance: 'كل حدث اعتماد أو رفض يُدقَّق بالحقول السبعة.'
                        },
                        {
                            code: 'SOP-IMP-04',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'تشغيل import:run على الخادم بـ systemd-run',
                            badge: 'ليلاً',
                            badgeColor: 'rose',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'تنفيذ دفعة كبيرة معتمدة على الخادم دون تعليق المتصفح.',
                            hint: 'لا تنفيذ داخل ساعات العمل.',
                            warning: 'يعمل الأمر ليلاً فقط (20:00 إلى 06:00 بتوقيت ليبيا) ما لم يُستعمل --force-hours بقرار. لا يعتمد على طابور ولا على مجدول. استعمل --execute للكتابة الحية.',
                            visualFlow: [
                                { name: 'نسخة احتياطية', icon: '💾' },
                                { name: 'systemd-run', icon: '🖥️' },
                                { name: 'متابعة', icon: '📈' }
                            ],
                            prerequisites: [
                                'دفعة معتمدة',
                                'نسخة احتياطية حديثة',
                                'مساحة حرة لا تقل عن ثلاثة أضعاف حجم القاعدة'
                            ],
                            steps: [
                                'تأكد من حالة «معتمدة» ومن نسخة احتياطية حديثة.',
                                'شغّل: systemd-run --unit=import-<رقم> --collect --uid=iiis --working-directory=/var/www/iiis_erp --property=Nice=10 --property=IOSchedulingClass=idle /usr/local/bin/frankenphp php-cli artisan import:run <رقم> --execute --until-done',
                                'تابع التقدم من شاشة الدفعة أو بالأمر import:status <رقم> أو journalctl -u import-<رقم> -f.',
                                'بعد الاكتمال شغّل import:verify <رقم> وتأكد من نتيجة «متسقة».'
                            ],
                            outputs: [
                                'دفعة منفّذة ومتحقق منها'
                            ],
                            governance: 'كل جزء منفّذ له كتابة تدقيق محمية؛ الأمر يستأنف من آخر مؤشر ولا يكرر سجلاً.'
                        },
                        {
                            code: 'SOP-IMP-05',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'الاستئناف بعد توقف تنفيذ الدفعة',
                            badge: 'عند الحاجة',
                            badgeColor: 'amber',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'استئناف دفعة توقفت بخطأ أو بانقطاع الخادم.',
                            hint: 'ما نُفّذ قبل التوقف سليم.',
                            warning: 'الجزء الذي توقف يُلغى كاملاً ولا يترك نصف سجل. أعد الأمر نفسه فيكمل من المؤشر دون تكرار.',
                            visualFlow: [
                                { name: 'قراءة الخطأ', icon: '🔍' },
                                { name: 'معالجة السبب', icon: '🛠️' },
                                { name: 'إعادة الأمر', icon: '▶️' }
                            ],
                            prerequisites: [
                                'دفعة بحالة «متوقفة بخطأ»'
                            ],
                            steps: [
                                'افتح الدفعة واقرأ سبب التوقف (مثل تعارض مع سجل قائم أو نفاد تسلسل الرقم الأكاديمي).',
                                'عالج السبب (تصحيح رمز أو سجل متعارض) دون حذف شيء.',
                                'أعد أمر التشغيل نفسه الظاهر في شاشة الدفعة. إن ظهر «تشغيل آخر يمسك قفل الاستيراد» فانتظر دقيقتين ثم أعده (منذ 2.24.0).',
                                'تحقق بـ import:verify <رقم>.'
                            ],
                            outputs: [
                                'دفعة مكتملة'
                            ],
                            governance: 'الاستئناف لا يغيّر ما نُفّذ سابقاً.'
                        },
                        {
                            code: 'SOP-IMP-06',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'قواعد التراجع عن دفعة استيراد',
                            badge: 'عند الحاجة',
                            badgeColor: 'rose',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'التراجع المنطقي عن دفعة كاملة بسبب مكتوب.',
                            hint: 'التراجع قبل أن تُستعمل السجلات المستوردة.',
                            warning: 'لا يُحذف أي سجل: تُبطَل السجلات المستوردة بوسم وتُستعاد الحقول المستبدلة كما كانت. يُمنع التراجع إن استُعملت (درجة عُدِّلت بفك اعتماد، وثيقة صادرة، ترحيل سنوي، نتائج معتمدة مركزياً أو معلنة، سجلات لاحقة فوقها) وتُعرض الاستعمالات. تراجع الدفعات الأحدث أولاً: الدرجات ثم القيود ثم الطلبة.',
                            visualFlow: [
                                { name: 'فحص الاستعمال', icon: '🔒' },
                                { name: 'سبب مكتوب', icon: '✍️' },
                                { name: 'إبطال', icon: '↩️' }
                            ],
                            prerequisites: [
                                'صلاحية import.rollback (دور مركزي)'
                            ],
                            steps: [
                                'افتح الدفعة المنفّذة واكتب سبب التراجع.',
                                'اضغط «تراجع عن الدفعة» (أو import:rollback <رقم> --reason=... للكبيرة).',
                                'إن ظهرت استعمالات فعالجها أو أبقِ الدفعة؛ لا تجاوز لها.',
                                'تحقق بـ import:verify <رقم>؛ التراجع الثاني لا يغيّر شيئاً.'
                            ],
                            outputs: [
                                'دفعة بحالة «تم التراجع»'
                            ],
                            governance: 'الأرقام الأكاديمية المولّدة لطالب مُبطَل تبقى محجوزة ولا تُعاد.'
                        },
                        {
                            code: 'SOP-IMP-07',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'بروفة الاستيراد على نسخة من الإنتاج',
                            badge: 'قبل أول دفعة',
                            badgeColor: 'violet',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'تجريب الدورة كاملة على نسخة مستعادة ثم مطابقتها للقطة قبل البروفة.',
                            hint: 'لا تنفيذ على الإنتاج قبل بروفة موقَّعة.',
                            warning: 'تُجرى على نسخة فقط. بعد التراجع الكامل يجب أن تتطابق الجداول الحية مع اللقطة عدداً وتجزئةً.',
                            visualFlow: [
                                { name: 'لقطة', icon: '📸' },
                                { name: 'استيراد', icon: '⬇️' },
                                { name: 'تراجع ومقارنة', icon: '⚖️' }
                            ],
                            prerequisites: [
                                'نسخة مستعادة من الإنتاج',
                                'موظف تقنية المعلومات'
                            ],
                            steps: [
                                'خذ لقطة: import:verify 0 --snapshot.',
                                'ارفع ملفات حقيقية وصحّحها واحسم المطابقات واعتمد ونفّذ ليلاً.',
                                'راجع الفروق وقِس السرعة وحجم WAL.',
                                'تراجع عن الدفعات ثم import:verify 0 --compare=<ملف اللقطة> ويجب أن تكون النتيجة «مطابقة تماماً».',
                                'وقّع موظف تقنية المعلومات تقرير البروفة.'
                            ],
                            outputs: [
                                'تقرير بروفة موقَّع'
                            ],
                            governance: 'البروفة لا تلمس قاعدة الإنتاج الحية.'
                        },
                        {
                            code: 'SOP-IMP-08',
                            system: 'import',
                            systemName: 'استيراد السجلات التاريخية',
                            title: 'مراجعة فروق النتائج الرسمية القديمة',
                            badge: 'بعد التنفيذ',
                            badgeColor: 'indigo',
                            role: 'موظف تقنية المعلومات / رئيس قسم الدراسات والامتحانات',
                            targetSection: 'import_hub',
                            targetAction: '',
                            targetLabel: 'فتح الاستيراد التاريخي ↗',
                            objective: 'مراجعة الفروق بين النتيجة الرسمية القديمة والحساب الموازي بقواعد العام نفسه.',
                            hint: 'النتيجة الرسمية تبقى كما صدرت.',
                            warning: 'المراجعة لا تغيّر النتيجة الرسمية. عام بلا حزمة قواعد منشورة يُتخطى بتنبيه ولا يُسمح فيه بوضع «محسوبة».',
                            visualFlow: [
                                { name: 'عرض الفروق', icon: '📊' },
                                { name: 'مراجعة', icon: '🧐' },
                                { name: 'تصعيد أو اعتماد', icon: '⚖️' }
                            ],
                            prerequisites: [
                                'صلاحية import.discrepancies.review'
                            ],
                            steps: [
                                'افتح الدفعة المنفّذة ثم «مقارنة النتائج الرسمية بالحساب الموازي» واضغط «عرض الفروق».',
                                'نزّل «تقرير المقارنة» لقائمة كاملة.',
                                'لكل فرق اكتب ملاحظة واختر «اعتماد الرسمي» أو «تصعيد».',
                                'ما صُعِّد يُحال إلى لجنة الدراسات والامتحانات.'
                            ],
                            outputs: [
                                'فروق مراجعة بقرار مكتوب'
                            ],
                            governance: 'كل قرار مراجعة يُدقَّق ولا يُعدّل أي نتيجة.'
                        },
                        {
                            code: 'SOP-DOC-01',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'إصدار وثيقة رسمية برقم تسلسلي ورمز تحقق',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع / رئيس وحدة الوثائق',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'إصدار استمارة نجاح أو كشف أو إفادة أو شهادة تُحفظ نسختها في الأرشيف وتحمل رمز QR يفتح صفحة التحقق.',
                            hint: 'ابحث عن الطالب ثم اختر نوع الوثيقة؛ يفحص النظام الشروط قبل أن يستهلك أي رقم: اعتماد النتائج مركزياً للوثائق التي تحمل نتيجة، وقيد الطالب النشط لشهادة حسن السيرة والتعريف، وتعريف أسماء الموقّعين المطلوبين. ما يُطبع من نتيجة هو ما اعتُمد مركزياً كما هو دون أي حساب في الوثيقة.',
                            warning: 'إن ظهر سبب المنع فعالجه ثم أعد المحاولة: لا يُصدر النظام وثيقة بنتيجة غير معتمدة، ولا بموقّع غير مُعرَّف. استمارة النجاح وإفادة النجاح للطالب الناجح فقط. الوثيقة الصادرة لا تُعدَّل ولا تُحذف.',
                            visualFlow: [
                                { name: 'فحص الشروط', icon: '🔎' },
                                { name: 'ترقيم وتوليد', icon: '🔢' },
                                { name: 'أرشفة وطباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'فتح وحدة الوثائق الرسمية من المدير العام',
                                'صلاحية documents.issue_branch (أو documents.issue_central للوثائق المركزية؛ منذ 2.35.1 يملكها مكتب الدراسة والامتحانات)',
                                'أسماء الموقّعين مُدخلة في إعدادات الموقّعين'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»؛ إن ظهرت بطاقة «نواقص الإصدار» أعلى الشاشة فهي تذكر كل وثيقة لا تصدر والخانة الناقصة فيها، فأكملها من «إعدادات الموقّعين» قبل البدء.',
                                'من تبويب «إصدار لطالب» ابحث عن الطالب بالاسم أو الرقم الأكاديمي.',
                                'اختر نوع الوثيقة والدور؛ إن ظهرت أسباب منع فاقرأها وعالجها.',
                                'اضغط «إصدار الوثيقة» ثم «عرض الوثيقة للطباعة».',
                                'في الإصدار بالجملة يظهر زر «طباعة» أمام كل وثيقة صدرت. ما لم تطبعه الآن تجده لاحقاً في «أرشيف الوثائق».'
                            ],
                            outputs: [
                                'وثيقة مؤرشفة برقم تسلسلي فريد ورمز QR'
                            ],
                            governance: 'الأرقام التسلسلية لا تُعاد، وكل إصدار يُسجَّل في سجل التدقيق المحمي.'
                        },
                        {
                            code: 'SOP-DOC-02',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'إعادة الطباعة وإعادة الإصدار والإلغاء',
                            badge: 'عند الحاجة',
                            badgeColor: 'amber',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع / رئيس وحدة الوثائق / مدير مكتب الدراسة والامتحانات',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح أرشيف الوثائق ↗',
                            objective: 'اختيار الإجراء الصحيح لوثيقة صدرت سابقاً: طباعة نسخة أخرى أم إصدار بديل أم إلغاء.',
                            hint: 'إعادة الطباعة تُخرج الملف المؤرشف نفسه بالرقم نفسه وبلا أي تغيير. إعادة الإصدار تنشئ وثيقة جديدة برقم جديد بالنتيجة والموقّعين الحاليين، وتصبح القديمة «أُعيد إصدارها». الإلغاء يوقف صلاحية الوثيقة بسبب مكتوب لا يقل عن 10 أحرف ولا يحذفها.',
                            warning: 'إذا ظهر تنبيه «تغيّرت النتائج» على وثيقة سارية فأعد إصدارها بدل طباعتها. لا تُطبع وثيقة ملغاة أو بانتظار الاعتماد المركزي.',
                            visualFlow: [
                                { name: 'إعادة طباعة', icon: '🖨️' },
                                { name: 'إعادة إصدار', icon: '🔁' },
                                { name: 'إلغاء', icon: '⛔' }
                            ],
                            prerequisites: [
                                'صلاحية documents.reprint للطباعة، وdocuments.archive.view لفتح الأرشيف (لمدير الفرع ومسؤول الامتحانات منذ 2.18.3)',
                                'صلاحية documents.reissue لإعادة الإصدار',
                                'صلاحية documents.revoke للإلغاء'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»، تبويب «أرشيف الوثائق»، واكتب في خانة البحث اسم الطالب أو رقم قيده أو رقم الوثيقة. يرى الفرع وثائقه فقط، والنوع والحالة والعام تحت «خيارات أخرى».',
                                'أول طباعة بعد الإصدار لا تحتاج سبباً. أي إعادة طباعة لاحقة للنسخة نفسها: اضغط «إعادة طباعة» واكتب سبباً (5 أحرف على الأقل)؛ السبب إلزامي ويُسجَّل في سجل التدقيق.',
                                'للتصحيح اضغط «إعادة إصدار» واكتب السبب، وللإبطال اضغط «إلغاء» واكتب سبباً واضحاً.'
                            ],
                            outputs: [
                                'نسخة مطبوعة من الأرشيف أو وثيقة بديلة برقم جديد أو وثيقة ملغاة'
                            ],
                            governance: 'لا يُعدَّل ولا يُحذف أي ملف مؤرشف؛ كل إجراء له حدث وقيد في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-DOC-03',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'صفحة التحقق العامة من الوثيقة',
                            badge: 'تعريفي',
                            badgeColor: 'slate',
                            role: 'أي جهة تتسلم وثيقة / مسؤول الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'معرفة ما تعرضه صفحة التحقق عند مسح رمز QR وما لا تعرضه.',
                            hint: 'تعرض الصفحة: اسم الطالب الكامل، ونوع الوثيقة، والرقم التسلسلي، وتاريخ الإصدار، والجهة، والعام الدراسي، والنتيجة أو نطاق التقدير، والحالة (سارية أو بانتظار الاعتماد المركزي أو ملغاة أو أُعيد إصدارها أو لا تطابق السجل). كشف سنوات النقل يظهر «بانتظار الاعتماد المركزي» وغير سارٍ حتى يعتمده مدير مكتب الدراسة والامتحانات.',
                            warning: 'الصفحة لا تعرض الرقم الوطني ولا العنوان ولا الهاتف ولا الدرجات التفصيلية ولا سبب الإلغاء. الوثائق القديمة المسجلة قبل النظام الجديد تبقى قابلة للتحقق بعرضها المقنَّع السابق.',
                            visualFlow: [
                                { name: 'مسح الرمز', icon: '📷' },
                                { name: 'مطابقة السجل', icon: '🔐' },
                                { name: 'عرض الحالة', icon: '✅' }
                            ],
                            prerequisites: [
                                'وثيقة صادرة من النظام تحمل رمز QR'
                            ],
                            steps: [
                                'امسح رمز QR المطبوع على الوثيقة أو افتح الرابط المكتوب أسفلها.',
                                'قارن الاسم والرقم التسلسلي بما هو مطبوع على الورقة.',
                                'إن ظهرت حالة غير «سارية» فلا تقبل الوثيقة وراجع الجهة المصدِرة.'
                            ],
                            outputs: [
                                'تأكيد صلاحية الوثيقة أو بيان سبب عدم صلاحيتها'
                            ],
                            governance: 'الصفحة مقيَّدة المعدل وتعرض حقولاً محددة سلفاً فقط.'
                        },
                        {
                            code: 'SOP-DOC-04',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'الاعتماد المركزي لكشف سنوات النقل',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مدير مكتب الدراسة والامتحانات',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح أرشيف الوثائق ↗',
                            objective: 'اعتماد كشوف سنوات النقل العامة التي أصدرتها الفروع قبل 2.30.0 وبقيت بانتظار الاعتماد. هذا الكشف لم يعد يصدر.',
                            hint: 'يصدر الفرع الكشف فيبقى «بانتظار الاعتماد المركزي» ولا يُطبع ولا يتحقق منه كصالح. من صندوق «وثائق بانتظار اعتمادك المركزي» اضغط «عرض القائمة» لتظهر كشوف كل الفروع.',
                            warning: 'لا ينطبق الاعتماد المزدوج إلا على هذا الكشف. وبعد الاعتماد لا يمكن التراجع عنه إلا بإلغاء الوثيقة بسبب مكتوب.',
                            visualFlow: [
                                { name: 'إصدار الفرع', icon: '🏫' },
                                { name: 'اعتماد مركزي', icon: '✅' },
                                { name: 'وثيقة سارية', icon: '📜' }
                            ],
                            prerequisites: [
                                'صلاحية documents.approve_central',
                                'صلاحية documents.archive.view'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»، تبويب «أرشيف الوثائق»، واضغط «عرض القائمة» في صندوق الاعتماد.',
                                'راجع الكشف ثم اضغط «اعتماد مركزي».'
                            ],
                            outputs: [
                                'كشف سنوات النقل بحالة «سارية» وقيد اعتماد في التدقيق'
                            ],
                            governance: 'الاعتماد حدث مسجَّل باسم المعتمِد وتاريخه في سجل التدقيق المحمي.'
                        },
                        {
                            code: 'SOP-DOC-05',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'قوالب الوثائق وأسماء الموقّعين ومسمياتهم',
                            badge: 'عند الحاجة',
                            badgeColor: 'amber',
                            role: 'مدير مكتب الدراسة والامتحانات / المدير العام',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح قوالب الوثائق ↗',
                            objective: 'تعديل نصوص الترويسة وعناوين الوثائق، وإدخال أسماء الموقّعين ومسمياتهم.',
                            hint: 'نصوص الترويسة والعنوان وتسمية «قسم / وحدة» تُعدَّل في «قوالب الوثائق والموقّعون» بإنشاء مسودة ثم معاينتها (علامة «معاينة» ولا تستهلك رقماً) ثم نشرها؛ والقالب المنشور مُجمَّد فتُصدر الوثائق الجديدة بالإصدار الأحدث وتحتفظ القديمة بقالبها. أما مسمى الموقّع واسمه فيُدخلان من إعدادات الموقّعين (حقل «الاسم المطبوع» لمن ليس مستخدماً كالوزير).',
                            warning: 'لا يصدر النظام أي وثيقة إلى أن يُدخل اسم كل موقّع مطلوب ومسماه؛ يظهر سبب المنع باسم الموقّع الناقص.',
                            visualFlow: [
                                { name: 'مسودة', icon: '📝' },
                                { name: 'معاينة', icon: '👁️' },
                                { name: 'نشر', icon: '🚀' }
                            ],
                            prerequisites: [
                                'صلاحية documents.templates.manage',
                                'صلاحية admin_settings.manage لتعديل الموقّعين'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»، تبويب «القوالب والموقّعون»، واختر نوع الوثيقة.',
                                'عدّل النصوص واضغط «حفظ كمسودة جديدة» ثم «معاينة».',
                                'اضغط «نشر» ليصير الإصدار الجديد هو المعتمد.',
                                'أدخل الأسماء والمسميات من إعدادات الموقّعين.'
                            ],
                            outputs: [
                                'إصدار قالب منشور جديد وموقّعون معرّفون'
                            ],
                            governance: 'نشر القالب يُسجَّل في التدقيق، ولا يُحذف أي إصدار.'
                        },
                        {
                            code: 'SOP-DOC-06',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'تشغيل الوثائق: مفتاح التوقيع والنسخ الاحتياطي ومحرك الطباعة وفحص الأرشيف',
                            badge: 'تشغيلي',
                            badgeColor: 'rose',
                            role: 'مشرف النظام / المدير العام',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'ضمان بقاء الوثائق الصادرة قابلة للتحقق وسليمة.',
                            hint: 'مفتاح DOCUMENT_SIGNATURE_KEY في ملف البيئة يُوقَّع به كل وثيقة؛ لا يُغيَّر ولا يُدوَّر أبداً بعد أول إصدار وإلا فشل التحقق من كل ما صدر. مجلد الأرشيف (storage/app/private/issued_documents) مشمول بالنسخ الاحتياطي ولا يُحذف. محرك الطباعة هو mpdf (ملف PDF) أو html (صفحة تُطبع من المتصفح) ويُبدَّل من إعداد documents.renderer بعد نجاح اختبار الخادم. وبعد كل نشر شغّل php artisan documents:verify-archive لفحص سلامة الملفات المؤرشفة.',
                            warning: 'تغيير المفتاح أو حذف ملف من الأرشيف يجعل الوثيقة «لا تطابق السجل». استرجع المجلد من النسخة الاحتياطية ولا تعدّل الملفات يدوياً.',
                            visualFlow: [
                                { name: 'نسخ احتياطي', icon: '💾' },
                                { name: 'فحص الأرشيف', icon: '🔍' },
                                { name: 'تقرير', icon: '📋' }
                            ],
                            prerequisites: [
                                'صلاحية الوصول للخادم',
                                'نسخة احتياطية موثقة قبل النشر'
                            ],
                            steps: [
                                'تأكد من وجود DOCUMENT_SIGNATURE_KEY ولا تغيّره.',
                                'بعد النشر شغّل documents:verify-archive وراجع أي اختلاف.',
                                'بعد تحديث حزم البرنامج أصدر وثيقة تجريبية على موقع الاختبار وراجعها قبل النشر (منذ 2.23.11).',
                                'لتبديل محرك الطباعة غيّر documents.renderer ثم أصدر وثيقة تجريبية وراجعها.'
                            ],
                            outputs: [
                                'تقرير فحص الأرشيف بلا أخطاء'
                            ],
                            governance: 'الأمر يُبلغ عن التلف ولا يصلحه ولا يحذف شيئاً.'
                        },
                        {
                            code: 'SOP-DOC-07',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'كشف أسماء الطلبة وكشف المناداة وكشف تفاصيل الأعمال',
                            badge: 'عند الطلب',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'طباعة كشف بأسماء طلبة المرحلة، وكشف مناداة لكل امتحان، وكشف يملؤه المدرس بتفاصيل درجة الأعمال.',
                            hint: 'في تبويب «كشوف للطباعة»: «كشف أسماء الطلبة» يضم المقيدين في العام والمرحلة مرتبين بالاسم بتوقيع مدير المعهد. بعد «عرض كشوف الرصد» يظهر بجانب كل كشف امتحان زر «كشف المناداة» (رقم الجلوس والاسم وخانة توقيع الطالب وتوقيع المراقب)، وبجانب كل كشف أعمال زر «تفاصيل الأعمال» (خانات فارغة للأنشطة اليومية والاختبارات التحريرية، لكل منهما نصف درجة الأعمال، ثم مجموع الأعمال، بتوقيع المدرس والمدير؛ منذ 2.21.2). كشف مناداة الدور الثاني يضم الراسبين في تلك المادة فقط (منذ 2.21.0). «كشوف الدرجات» (منذ 2.24.0): اختر «الفصل الأول» للسنتين الأولى والثانية، أو «الفترة الأولى» أو «الفترة الأولى والثانية» للسنة الثالثة؛ يضم كل طلبة الفرع في المرحلة مرتبين أبجدياً، بمجموع كل مقرر من الكشوف المعتمدة، ثم المجموع والنسبة. المقرر الذي لم يُعتمد كشفه يظهر «—». منذ 2.25.3: كل كشوف الدرجات فيها رقم القيد، و«نهاية العام الدراسي» لكل السنوات يعرض نتيجة الدور الأول المعتمدة مركزياً: درجة كل مقرر ثم المجموع والنسبة والتقدير والنتيجة؛ الطالب الذي لم تُعتمد نتيجته يظهر «—». منذ 2.26.0: «الكشف النهائي - الدور الأول» و«الكشف النهائي - الدور الثاني»: درجة كل فصل أو فترة لكل مقرر ثم مجموعه، والطلبة مجمّعون حسب النتيجة (الناجحون، ثم طلاب الدور الثاني مع مقرراتهم، ثم الراسبون)، ثم إحصائية الدور وأربعة توقيعات، ويُطبع على ورق A3 بالعرض. قبل الطباعة اضبط أسماء الموقعين في «الإعدادات الإدارية» ← «مسميات التوقيعات والاعتمادات» ← «الكشف النهائي للعام الدراسي». منذ 2.29.1: كشوف الفصل والفترات لا تضم طلبة الانتساب لأن لهم امتحان نهاية العام فقط، ويُكتب عددهم أسفل الكشف. وعند إصدار وثيقة نتيجة اختر الدور الذي ظهرت فيه نتيجة الطالب؛ لا تصدر وثيقة لدور ليس له فيه نتيجة.',
                            warning: 'المدرس يرصد مجموع الأعمال وحده في المنظومة؛ التفاصيل تبقى على الورق لدى المعهد.',
                            visualFlow: [
                                { name: 'العام والمرحلة', icon: '🎯' },
                                { name: 'اختيار الكشف', icon: '📋' },
                                { name: 'طباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'صلاحية إصدار الوثائق',
                                'كشف رصد مفتوح للمادة (لكشف المناداة وتفاصيل الأعمال)'
                            ],
                            steps: [
                                'من «الوثائق والكشوف» افتح تبويب «كشوف للطباعة» واختر العام والمرحلة.',
                                'لكشف الأسماء اضغط «طباعة كشف الأسماء».',
                                'لكشف المناداة أو تفاصيل الأعمال اضغط «عرض كشوف الرصد» ثم الزر المطلوب بجانب المادة.'
                            ],
                            outputs: [
                                'كشف مطبوع بتوقيع مدير المعهد'
                            ],
                            governance: 'الكشوف للطباعة فقط: بلا رقم تسلسلي ولا أرشفة، وكل طباعة تُسجَّل في التدقيق.'
                        },
                        {
                            code: 'SOP-DOC-08',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'بطاقة تقدير درجات سنوات النقل',
                            badge: 'عند الطلب',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'إصدار بطاقة درجات لطالب في السنة الأولى أو الثانية من المعهد، بدرجات كل المواد ونتيجته المعتمدة.',
                            hint: 'من «إصدار لطالب» اختر الطالب ثم نوع الوثيقة «بطاقة تقدير درجات سنوات النقل». تطبع البطاقة النتيجة المعتمدة مركزياً كما هي، برقم تسلسلي ورمز تحقق وتُؤرشف. يوقّعها رئيس قسم الدراسة والامتحانات بالمعهد ومدير المعهد (قرار الإدارة 14 ديسمبر 2026؛ منذ 2.22.0). منذ 2.30.0 تحل محل استمارة النجاح والكشف العام لسنوات النقل.',
                            warning: 'لا تصدر البطاقة قبل الاعتماد المركزي لنتائج الفرع، ولا لطالب السنة الثالثة (له استمارة نجاح الدبلوم وإفادة النجاح). اكتب اسمي الموقّعين في «إعدادات الموقّعين» تحت «بطاقة تقدير درجات سنوات النقل» قبل أول إصدار.',
                            visualFlow: [
                                { name: 'اختيار الطالب', icon: '🔎' },
                                { name: 'بطاقة تقدير درجات سنوات النقل', icon: '📄' },
                                { name: 'إصدار وطباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'صلاحية documents.issue_branch',
                                'نتائج الفرع معتمدة مركزياً',
                                'اسما الموقّعين مُدخلان في إعدادات الموقّعين'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»، تبويب «إصدار لطالب»، وابحث عن الطالب.',
                                'اختر «بطاقة تقدير درجات سنوات النقل» والدور، ثم «إصدار الوثيقة».',
                                'اضغط «عرض الوثيقة للطباعة»، ثم وقّع واختم.'
                            ],
                            outputs: [
                                'بطاقة درجات مؤرشفة برقم تسلسلي يبدأ بـ TTR ورمز QR'
                            ],
                            governance: 'البطاقة تطبع النتيجة المعتمدة دون أي حساب، وكل إصدار يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-DOC-10',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'وثيقة رسوب لطالب السنة الثالثة',
                            badge: 'عند الطلب',
                            badgeColor: 'blue',
                            role: 'وحدة الوثائق بالإدارة العامة',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'إصدار وثيقة بدرجات كل المواد لطالب السنة الثالثة الذي رسب في نتيجته النهائية.',
                            hint: 'من «إصدار لطالب» اختر الطالب ثم «وثيقة رسوب» (منذ 2.31.0). تطبع الوثيقة النتيجة المعتمدة مركزياً كما هي، برقم تسلسلي ورمز تحقق وتُؤرشف.',
                            warning: 'لا تصدر لطالب ما زال له دور ثانٍ أو امتحان ملحق، ولا لطالب ناجح. اكتب اسمي الموقّعين تحت «وثيقة رسوب (السنة الثالثة)» في «مسميات التوقيعات والاعتمادات» قبل أول إصدار.',
                            visualFlow: [
                                { name: 'اختيار الطالب', icon: '🔎' },
                                { name: 'وثيقة رسوب', icon: '📄' },
                                { name: 'إصدار وطباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'صلاحية إصدار الوثائق المركزية',
                                'نتيجة الطالب النهائية معتمدة مركزياً',
                                'اسما الموقّعين مُدخلان في إعدادات الموقّعين'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»، تبويب «إصدار لطالب»، وابحث عن الطالب.',
                                'اختر «وثيقة رسوب» والدور الذي ظهرت فيه النتيجة النهائية، ثم «إصدار الوثيقة».',
                                'اضغط «عرض الوثيقة للطباعة»، ثم وقّع واختم.'
                            ],
                            outputs: [
                                'وثيقة مؤرشفة برقم تسلسلي يبدأ بـ G3F ورمز QR'
                            ],
                            governance: 'الوثيقة تطبع النتيجة المعتمدة دون أي حساب، وكل إصدار يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-DOC-09',
                            system: 'documents',
                            systemName: 'الوثائق الرسمية',
                            title: 'فهرس الوثائق والكشوف',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع / وحدة الوثائق',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'معرفة كل ما يُستخرج من القسم من مكان واحد، والوصول إليه بضغطة.',
                            hint: 'تبويب «الفهرس» فيه ثلاث مجموعات: «وثائق الطالب» (تصدر برقم تسلسلي لطالب أو بالجملة)، و«كشوف جماعية» (تُطبع دون رقم تسلسلي)، و«قوائم وكشوف النتائج» (تُفتح في شاشة التقارير).',
                            warning: 'الفهرس يعرض ما تسمح به صلاحيتك فقط. الكشوف التي تُطبع من شاشة أخرى (قائمة المرشحين، كشف المراجعة، كشوف الإعلان) يفتح زرها تلك الشاشة.',
                            visualFlow: [
                                { name: 'الفهرس', icon: '📋' },
                                { name: 'لطالب أو بالجملة أو فتح', icon: '🎯' },
                                { name: 'إصدار أو طباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'فتح وحدة الوثائق الرسمية من المدير العام',
                                'صلاحية إصدار الوثائق'
                            ],
                            steps: [
                                'افتح «الوثائق والكشوف»؛ يظهر تبويب «الفهرس» أولاً.',
                                'لوثيقة طالب اضغط «لطالب» بجانبها ثم ابحث عن الطالب؛ يُختار نوع الوثيقة تلقائياً. ولعدة طلاب اضغط «بالجملة».',
                                'لكشف جماعي اضغط «فتح» ثم اختر العام والمرحلة واطبع.',
                                'لقائمة من قوائم النتائج اضغط «فتح في التقارير».'
                            ],
                            outputs: [
                                'وثيقة مؤرشفة برقم تسلسلي، أو كشف مطبوع، أو تقرير مفتوح'
                            ],
                            governance: 'الفهرس لا يصدر شيئاً بنفسه: شروط الإصدار وتسجيل الطباعة كما هي في كل تبويب.'
                        },
                        {
                            code: 'SOP-REP-01',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'قراءة «أولي» و«معتمد» وصيغة نسبة النجاح',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'مدير الإدارة / مكتب الدراسة والامتحانات / مدير الفرع',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'فهم الأرقام المعروضة: متى تُحتسب النتائج رسمياً، وكيف تُحسب نسبة النجاح.',
                            hint: 'الأرقام الرسمية تأتي من النتائج المعتمدة مركزياً فقط. الصفوف المعلَّمة «أولي» لم تُعتمد مركزياً بعد، وتظهر لمن يملك صلاحيتها عند طلبها ولا تدخل في المجاميع الرسمية. نسبة النجاح = الناجحون ÷ (الناجحون + الراسبون)؛ الغائبون (بعذر أو بدون) والمنقولون ومن ينتظر دوراً لاحقاً خارج المقام.',
                            warning: 'القسمة على صفر تظهر «لا ينطبق» وليست صفراً. إن ظهر شريط «فروع غير معتمدة» فالأرقام ناقصة بتلك الفروع. أرقام الفرع الرسمية تُحدَّث فور اعتماد نتائجه مركزياً (منذ 2.22.1). تقرير توزيع التقديرات يُرشَّح بالمرحلة والدور (منذ 2.24.0).',
                            visualFlow: [
                                { name: 'اختيار التقرير', icon: '📊' },
                                { name: 'قراءة حالة الاعتماد', icon: '✅' },
                                { name: 'تفسير النسبة', icon: '🧮' }
                            ],
                            prerequisites: [
                                'فتح وحدة التقارير والإحصائيات من المدير العام',
                                'صلاحية التقرير المطلوب'
                            ],
                            steps: [
                                'افتح «التقارير والإحصائيات» واختر التقرير والعام.',
                                'اقرأ «آخر تحديث» وشريط الفروع غير المعتمدة قبل الاستشهاد بالأرقام.',
                                'للأرقام الأولية فعّل «إظهار الأرقام الأولية» إن كانت صلاحيتك تسمح.'
                            ],
                            outputs: [
                                'أرقام موثوقة مع بيان حالة الاعتماد'
                            ],
                            governance: 'التقارير للقراءة فقط ولا تغيّر أي بيانات أكاديمية.'
                        },
                        {
                            code: 'SOP-REP-02',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'قوائم الناجحين والراسبين والأوائل وحاجز الاعتماد المركزي',
                            badge: 'موسمي',
                            badgeColor: 'amber',
                            role: 'مسؤول امتحانات الفرع / مدير الفرع / رئيس وحدة الوثائق',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'إصدار قوائم الأسماء بعد الاعتماد المركزي لنتائج الفرع.',
                            hint: 'قوائم الناجحين والراسبين والأوائل لا تظهر قبل الاعتماد المركزي لنتائج الفرع والدور؛ الكشف العام للنتيجة يُتاح بعد الاعتماد النهائي للفرع. تعرض القوائم الاسم والرقم الأكاديمي ورقم الجلوس فقط، ولا تعرض الهوية الوطنية أو العنوان.',
                            warning: 'رسالة «لا يمكن إصدار القوائم قبل الاعتماد المركزي» ليست خطأً فنياً: انتظر اعتماد الإدارة العامة.',
                            visualFlow: [
                                { name: 'انتظار الاعتماد', icon: '⏳' },
                                { name: 'اختيار الفرع والدور', icon: '🎯' },
                                { name: 'عرض القائمة', icon: '📋' }
                            ],
                            prerequisites: [
                                'اعتماد مركزي لنتائج الفرع في الدور المطلوب',
                                'صلاحية قوائم التقارير'
                            ],
                            steps: [
                                'اختر القائمة والعام والفرع والدور.',
                                'إن ظهر منع الاعتماد المركزي فراجع الإدارة العامة.',
                                'للأوائل: عدد الأوائل لكل مستوى من سياسة العام الدراسي، وقاعدة التعادل مطبوعة أسفل القائمة.'
                            ],
                            outputs: [
                                'قائمة اسمية بحسب الاعتماد'
                            ],
                            governance: 'لا تتجاوز القائمة حاجز الاعتماد المركزي لأي مستخدم، ومنهم الإدارة العامة.'
                        },
                        {
                            code: 'SOP-REP-03',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'تصدير التقارير وتدقيق القوائم الاسمية',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'من يملك صلاحية reports.export',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'تنزيل التقرير بصيغة Excel أو PDF أو نسخة للطباعة بالأرقام نفسها المعروضة.',
                            hint: 'الملف يُبنى من المصدر نفسه الذي تُبنى منه الشاشة، فلا تختلف الأرقام. يُسجَّل كل تصدير أو طباعة لقائمة اسمية (ناجحون، راسبون، أوائل، أصفار، غياب بالأسماء، شاذة، متعثرون) في سجل التدقيق قبل إنتاج الملف، وإن تعذر التدقيق فلا يصدر ملف. خيار PDF يظهر فقط عندما يكون المحرك جاهزاً وإلا تُعرض «نسخة للطباعة».',
                            warning: 'إن تجاوز عدد الصفوف سقف التصدير فضيّق المرشحات (فرع أو مستوى). لا تحتفظ بالملفات الاسمية خارج النظام.',
                            visualFlow: [
                                { name: 'اختيار الصيغة', icon: '📄' },
                                { name: 'تدقيق مسبق', icon: '🔏' },
                                { name: 'تنزيل', icon: '⬇️' }
                            ],
                            prerequisites: [
                                'صلاحية reports.export وصلاحية التقرير'
                            ],
                            steps: [
                                'اعرض التقرير ثم اضغط «تصدير Excel» أو «تصدير PDF» أو «نسخة للطباعة».',
                                'القوائم الاسمية تُدقَّق تلقائياً: لا خطوة إضافية.'
                            ],
                            outputs: [
                                'ملف مطابق للشاشة وسجل تدقيق للقوائم الاسمية'
                            ],
                            governance: 'سجل التشغيل والتدقيق للإضافة فقط ولا يُعدَّل.'
                        },
                        {
                            code: 'SOP-REP-04',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'التحديث المجدول للمجاميع وما يُفعل عند الشك في الأرقام',
                            badge: 'أسبوعي',
                            badgeColor: 'amber',
                            role: 'مسؤول الخادم',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'إبقاء مجاميع التقارير مطابقة للنتائج دون الاعتماد على عامل طوابير.',
                            hint: 'تتحدث المجاميع عند اعتماد النتائج مباشرة، والمجدول يُشغّل reports:rebuild-aggregates --stale كل خمس دقائق، وليلاً reports:verify-aggregates الذي يقارن المخزَّن بإعادة عدّ حية ويصلح الفروق. التشغيل اليدوي الكامل reports:rebuild-aggregates --all عند الحاجة فقط.',
                            warning: 'لا تحذف صفوف المجاميع: هي مشتقة وتُصفَّر ولا تُحذف. استخدم reports:bench على نسخة تجريبية فقط ولا تشغّله في الإنتاج.',
                            visualFlow: [
                                { name: 'مراجعة آخر تحديث', icon: '🕒' },
                                { name: 'تشغيل التحقق', icon: '🔍' },
                                { name: 'إعادة البناء', icon: '🔄' }
                            ],
                            prerequisites: [
                                'صلاحية الوصول للخادم',
                                'المجدول يعمل (cron/schedule:run)'
                            ],
                            steps: [
                                'إن بدت الأرقام قديمة شغّل reports:rebuild-aggregates --stale ثم أعد فتح التقرير.',
                                'للتحقق شغّل reports:verify-aggregates --all وراجع أي فرق.',
                                'إن بقي فرق شغّل reports:rebuild-aggregates --all ثم أبلغ فريق التطوير.'
                            ],
                            outputs: [
                                'مجاميع مطابقة للعدّ الحي'
                            ],
                            governance: 'لا يلمس الأمران أي سجل أكاديمي، ويكتبان في جداول المجاميع فقط.'
                        },
                        {
                            code: 'SOP-REP-05',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'التقارير الإدارية: الغياب والأصفار والاكتمال والدرجات الشاذة',
                            badge: 'أسبوعي',
                            badgeColor: 'blue',
                            role: 'مسؤول امتحانات الفرع / مكتب الدراسة والامتحانات',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'متابعة جودة رصد الدرجات والغياب أثناء العام.',
                            hint: 'تقرير الغياب بالأعداد، والأسماء في التفصيل (فرع وعام محددان). الأصفار تميّز الدرجة الصفرية المرصودة عن الغياب. الاكتمال يبيّن الكشوف المعتمدة من الفرع ومركزياً. الدرجات الشاذة تقارن درجة الطالب بمتوسط بقية مقرراته في الفترة نفسها، وحدّها قابل للتعديل من الإعدادات. الطلبة المتعثرون يتبعون حاجز الاعتماد المركزي.',
                            warning: 'تقرير الدرجات الشاذة يحتاج فرعاً وعاماً. الأسماء في هذه التقارير تُدقَّق عند تصديرها.',
                            visualFlow: [
                                { name: 'اختيار التقرير', icon: '📊' },
                                { name: 'تحديد الفرع والعام', icon: '🎯' },
                                { name: 'مراجعة النتائج', icon: '🧐' }
                            ],
                            prerequisites: [
                                'صلاحية التقارير الإدارية'
                            ],
                            steps: [
                                'اختر التقرير الإداري المطلوب وحدّد العام والفرع.',
                                'لتفصيل الغياب بالأسماء فعّل «عرض الأسماء».',
                                'عالج ما تجده في شاشة رصد الدرجات لا هنا: التقارير لا تعدّل.'
                            ],
                            outputs: [
                                'قوائم مراجعة للرصد'
                            ],
                            governance: 'التقارير للقراءة فقط ولا تُغيّر أي درجة.'
                        },
                        {
                            code: 'SOP-REP-06',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'التقرير الدوري للفرع ومطابقة ما بعد الترحيل',
                            badge: 'فصلي',
                            badgeColor: 'blue',
                            role: 'مدير الفرع / مكتب الدراسة والامتحانات',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'تسجيل الفرع لبيانات عامه الدراسي ومراجعة الإدارة العامة لها ومطابقة الترحيل.',
                            hint: 'يسجّل مدير الفرع تاريخ البدء الفعلي والامتحانات الجزئية والفصلية وعدد المتقدمين للنهائي وعدد الفصول لكل مرحلة، ويُدقَّق كل تغيير. ترى الإدارة العامة كل الفروع في جدول واحد، والمتأخر يُعلَّم بعد مهلة محددة في الإعدادات. مطابقة ما بعد الترحيل تقارن ناجحي العام بالمقيدين فعلاً في العام التالي وتعرض كل فرق.',
                            warning: 'الحقل غير المسجل يظهر «غير مسجل». لا يسجّل مستخدم الإدارة العامة نيابة عن الفرع.',
                            visualFlow: [
                                { name: 'تسجيل الفرع', icon: '📝' },
                                { name: 'مراجعة مركزية', icon: '👁️' },
                                { name: 'مطابقة الترحيل', icon: '⚖️' }
                            ],
                            prerequisites: [
                                'صلاحية التسجيل للفرع، وصلاحية الاطلاع للإدارة العامة'
                            ],
                            steps: [
                                'افتح «التقرير الدوري للفروع» واكتب بيانات فرعك ثم احفظ.',
                                'للإدارة العامة: راجع الفروع المتأخرة.',
                                'بعد الترحيل افتح «مطابقة ما بعد الترحيل» وعالج الفروق.'
                            ],
                            outputs: [
                                'تقرير دوري مسجّل وقائمة فروق الترحيل'
                            ],
                            governance: 'كل تسجيل أو تعديل يُسجَّل في التدقيق باسم من أجراه.'
                        },
                        {
                            code: 'SOP-REP-07',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'قائمة الطلبة الموقوفين وقائمة طلبة السنة الاستثنائية',
                            badge: 'عند الطلب',
                            badgeColor: 'blue',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع / مكتب الدراسة والامتحانات',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'معرفة من أُوقف قيده ولماذا، ومن قُيّد في سنة استثنائية وبأي قرار.',
                            hint: '«الطلبة الموقوفون» تعرض كل طالب أُوقف قيده في العام المختار مع سبب الإيقاف وتاريخه، سواء أُوقف بقرار تغيير قيد أو بطلب إيقاف. «طلبة السنة الاستثنائية» تعرض الطلبة المقيدين في سنة استثنائية مع حالة القيد ورقم القرار. لا تحتاج القائمتان اعتماد النتائج (منذ 2.20.0).',
                            warning: 'القائمة للعام المختار: الطالب الذي استأنف قيده في عام لاحق يظهر موقوفاً في عام إيقافه فقط.',
                            visualFlow: [
                                { name: 'اختيار القائمة', icon: '📋' },
                                { name: 'العام والفرع', icon: '🎯' },
                                { name: 'طباعة أو Excel', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'صلاحية قوائم التقارير'
                            ],
                            steps: [
                                'من «التقارير والإحصائيات» اختر «الطلبة الموقوفون» أو «طلبة السنة الاستثنائية».',
                                'اختر العام والفرع، والمستوى وصفة القيد عند الحاجة، ثم اعرض القائمة.',
                                'للطباعة أو ملف Excel استعمل أزرار التصدير أعلى القائمة.'
                            ],
                            outputs: [
                                'قائمة اسمية بالموقوفين مع السبب، وقائمة اسمية بطلبة السنة الاستثنائية مع رقم القرار'
                            ],
                            governance: 'كل طباعة أو تصدير للقائمتين يُسجَّل في التدقيق لأنها قوائم بأسماء الطلاب.'
                        },
                        {
                            code: 'SOP-REP-08',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'كشف الرسوب في المقررات لكل الطلبة أو لطالب معين',
                            badge: 'بعد النتائج',
                            badgeColor: 'blue',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع / مكتب الدراسة والامتحانات',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'معرفة المقررات التي رسب فيها كل طالب أو غاب عنها، لكل طلبة الفرع أو لطالب واحد.',
                            hint: '«كشف الرسوب في المقررات» يذكر لكل طالب رسب أو غاب في مقرر واحد على الأقل أسماء تلك المقررات وعددها. ويشمل الغائب عن كل المقررات. لطالب معين اكتب رقمه الأكاديمي أو جزءاً من اسمه في خانة «طالب معيّن». يظهر الكشف بعد اعتماد النتائج مركزياً مثل قائمة الراسبين (منذ 2.21.0).',
                            warning: 'الكشف للدور المختار: اختر «الدور الثاني» لرؤية من بقي راسباً بعده.',
                            visualFlow: [
                                { name: 'اختيار الكشف', icon: '📋' },
                                { name: 'العام والفرع والدور', icon: '🎯' },
                                { name: 'طباعة أو Excel', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'صلاحية قوائم التقارير',
                                'نتائج معتمدة مركزياً للدور المختار'
                            ],
                            steps: [
                                'من «التقارير والإحصائيات» اختر «كشف الرسوب في المقررات».',
                                'اختر العام والفرع والدور، واكتب رقم الطالب أو اسمه إن أردت طالباً واحداً، ثم اعرض الكشف.',
                                'للطباعة أو ملف Excel استعمل أزرار التصدير أعلى الكشف.'
                            ],
                            outputs: [
                                'كشف اسمي بالمقررات التي رسب فيها كل طالب'
                            ],
                            governance: 'كل طباعة أو تصدير يُسجَّل في التدقيق لأنه كشف بأسماء الطلاب.'
                        },
                        {
                            code: 'SOP-REP-09',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'قائمة الطلبة المستنفذين للسنوات الدراسية',
                            badge: 'بعد النتائج',
                            badgeColor: 'blue',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع / مكتب الدراسة والامتحانات',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'معرفة من رسب سنوات متتالية بلغت العدد المسموح، قبل الترحيل وطلبات السنة الاستثنائية.',
                            hint: 'تعرض القائمة كل طالب رسب في العام المختار وبلغت سنوات رسوبه المتتالية العدد المسموح لصفة قيده، مع عدد سنواته والمسموح وهل أُعطي سنة استثنائية بعدها. العدد المسموح يُضبط في محرر قواعد كل عام (قسم الإعادة)، فإن لم يُضبط لصفة قيد ذكرت القائمة ذلك ولم تعرض طلابها. تظهر بعد اعتماد النتائج مركزياً (منذ 2.21.0).',
                            warning: 'القائمة تتبع قواعد العام المختار: تعديل العدد في محرر القواعد يغيّر من يظهر فيها.',
                            visualFlow: [
                                { name: 'اختيار القائمة', icon: '📋' },
                                { name: 'العام والفرع', icon: '🎯' },
                                { name: 'طباعة أو Excel', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'صلاحية قوائم التقارير',
                                'نتائج معتمدة مركزياً',
                                'عدد سنوات الرسوب المسموحة مضبوط في قواعد العام'
                            ],
                            steps: [
                                'من «التقارير والإحصائيات» اختر «الطلبة المستنفذون للسنوات الدراسية».',
                                'اختر العام والفرع، والمستوى وصفة القيد عند الحاجة، ثم اعرض القائمة.',
                                'للطباعة أو ملف Excel استعمل أزرار التصدير أعلى القائمة.'
                            ],
                            outputs: [
                                'قائمة اسمية بالمستنفذين مع عدد سنوات الرسوب'
                            ],
                            governance: 'كل طباعة أو تصدير يُسجَّل في التدقيق لأنها قائمة بأسماء الطلاب.'
                        },
                        {
                            code: 'SOP-REP-11',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'متابعة الطلبة المعرضين للتسرب',
                            badge: 'شهري',
                            badgeColor: 'blue',
                            role: 'مدير الفرع / مسؤول امتحانات الفرع / مكتب الدراسة والامتحانات',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'معرفة من يُخشى انقطاعه عن الدراسة والتواصل مع ولي أمره قبل أن ينقطع.',
                            hint: 'تُحسب نقاط لكل طالب: الغياب اليومي بلا عذر 1 عند 5% و2 عند 10% و3 عند 15%، والغياب بلا عذر عن مقرر أو مقررين 1 وعن ثلاثة فأكثر 3، ودرجة دون النصف في مقرر أو مقررين 1 وفي ثلاثة فأكثر 2، وإعادة السنة 2. يظهر من بلغ نقطتين (متوسط)، وثلاث نقاط فأكثر خطر مرتفع (منذ 2.37.0).',
                            warning: 'دقة الكشف بقدر ما يُسجَّل: من لا حضور له ولا درجات لا يظهر، ويذكر الكشف عددهم أسفله.',
                            visualFlow: [
                                { name: 'اختيار الفرع', icon: '🎯' },
                                { name: 'قراءة السبب', icon: '📋' },
                                { name: 'المتابعة', icon: '📞' }
                            ],
                            prerequisites: [
                                'صلاحية التقارير الإدارية',
                                'تسجيل الحضور اليومي ورصد الدرجات أولاً بأول'
                            ],
                            steps: [
                                'من «التقارير والإحصائيات» اختر «الطلبة المعرضون للتسرب».',
                                'اختر العام والفرع، والمستوى وصفة القيد عند الحاجة، ثم اعرض الكشف.',
                                'ابدأ بمن خطره مرتفع، واقرأ السبب، وتواصل مع الطالب أو ولي أمره.',
                                'للطباعة أو ملف Excel استعمل أزرار التصدير أعلى الكشف.'
                            ],
                            outputs: [
                                'كشف بأسماء الطلبة المعرضين للتسرب ودرجة الخطر والسبب'
                            ],
                            governance: 'الكشف للمتابعة فقط ولا يغيّر حالة الطالب. كل طباعة أو تصدير يُسجَّل في التدقيق لأنه كشف بأسماء الطلاب.'
                        },
                        {
                            code: 'SOP-REP-10',
                            system: 'reports',
                            systemName: 'التقارير والإحصائيات',
                            title: 'اختيار التقرير من القائمة الجانبية',
                            badge: 'يومي',
                            badgeColor: 'blue',
                            role: 'كل من يملك صلاحية تقرير',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'الوصول إلى التقرير المطلوب من قائمة مجمّعة بدل قائمة واحدة طويلة.',
                            hint: 'التقارير في خمس مجموعات: نسب النجاح، كشوف النتائج، قوائم الطلبة، متابعة الرصد، الأعداد والمطابقة. تحت اسم التقرير سطر يقول ما فيه. «أرقام العام» أعلى الشاشة، و«إعدادات التقارير» في أسفلها.',
                            warning: 'القائمة تعرض ما تسمح به صلاحيتك فقط. على الشاشات الصغيرة تُستبدل القائمة الجانبية بخانة «التقرير».',
                            visualFlow: [
                                { name: 'اختيار التقرير', icon: '📊' },
                                { name: 'الفلاتر', icon: '🎯' },
                                { name: 'عرض وتصدير', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'فتح وحدة التقارير والإحصائيات من المدير العام',
                                'صلاحية التقرير المطلوب'
                            ],
                            steps: [
                                'افتح «التقارير والإحصائيات»، واختر التقرير من القائمة الجانبية أو اكتب جزءاً من اسمه في «بحث في التقارير».',
                                'اختر العام وبقية الفلاتر الظاهرة، ثم «عرض التقرير».',
                                'للحفظ أو الطباعة استعمل «تصدير Excel» أو «تصدير PDF» أو «نسخة للطباعة».'
                            ],
                            outputs: [
                                'تقرير معروض قابل للتصدير'
                            ],
                            governance: 'الشاشة للقراءة فقط، وكل تصدير لقائمة بأسماء الطلاب يُسجَّل في التدقيق.'
                        },
                        {
                            code: 'SOP-STU-13',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تغيير الحالة السنوية للطالب يدوياً',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'مدير مكتب الدراسة والامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'تصحيح حالة قيد الطالب في العام (مقيد، موقوف، منقطع) بسبب مكتوب.',
                            hint: 'الصفحة «الحالة السنوية» ضمن «النتائج والترفيع». الحالات الناتجة عن النتيجة (ناجح، راسب، متخرج) لا تُغيَّر من هنا.',
                            warning: 'لا يُقبل التغيير إن كان للطالب نتيجة محتسبة، أو طلب مفتوح، أو دخل قيده في الترحيل، أو أُغلق العام.',
                            visualFlow: [
                                { name: 'اختيار الطالب', icon: '👤' },
                                { name: 'الحالة والسبب', icon: '📝' },
                                { name: 'حفظ', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية «تغيير الحالة السنوية»',
                                'وحدة النتائج والترفيع مفتوحة'
                            ],
                            steps: [
                                'افتح «الحالة السنوية» وابحث عن الطالب بالاسم أو الرقم الأكاديمي.',
                                'في صف العام المطلوب اضغط «تغيير».',
                                'اختر الحالة الجديدة واكتب السبب ثم احفظ.',
                                'إن ظهر سبب المنع بدل الزر، فالتغيير يمر عبر طلبات الطلاب.'
                            ],
                            outputs: ['حالة سنوية محدَّثة للطالب'],
                            governance: 'كل تغيير يُسجَّل في سجل التدقيق بالحالة القديمة والجديدة والسبب واسم من أجراه.'
                        },
                        {
                            code: 'SOP-STU-14',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'إصدار الوثائق بالجملة وطباعة قوائم الامتحانات',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'من يملك صلاحية إصدار الوثائق، ولجنة الامتحانات للقوائم',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'إصدار وثيقة واحدة لمجموعة طلاب دفعة واحدة، وطباعة قائمة المرشحين وقائمة الأرقام السرية.',
                            hint: 'بعد «إصدار للمحددين» تُصدر الشاشة الوثائق تباعاً ويظهر العدد «صدرت كذا من كذا» حتى «اكتملت الدفعة». أبقِ الشاشة مفتوحة حتى تكتمل؛ إن أُغلقت أو انقطع الاتصال فاضغط «تحديث» ليتابع من حيث توقف دون تكرار أي وثيقة. قوائم الامتحانات في شاشة أرقام الجلوس، بطاقة «طباعة القوائم».',
                            warning: 'الحد الأقصى 200 طالب في الدفعة. قائمة الأرقام السرية للدبلوم ولمن يدير الأرقام السرية في الإدارة العامة فقط.',
                            visualFlow: [
                                { name: 'النوع والمستوى', icon: '📄' },
                                { name: 'تحديد الطلاب', icon: '👤' },
                                { name: 'إصدار', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'الموقّعون معرَّفون لنوع الوثيقة',
                                'أرقام الجلوس صادرة قبل طباعة قائمة المرشحين'
                            ],
                            steps: [
                                'في «الوثائق والكشوف»، تبويب «إصدار بالجملة»: اختر النوع والعام والمستوى ثم «عرض الطلاب».',
                                'حدّد الطلاب ثم اضغط «إصدار للمحددين».',
                                'انتظر حتى تظهر «اكتملت الدفعة» (أو اضغط «تحديث» إن توقف الإصدار)، وراجع من رُفض وسبب رفضه.',
                                'للقوائم: افتح شاشة أرقام الجلوس، اختر المستوى، ثم «قائمة المرشحين» أو «قائمة الأرقام السرية».'
                            ],
                            outputs: ['وثائق بأرقام تسلسلية في الأرشيف', 'قائمة مرشحين وقائمة أرقام سرية مطبوعتان'],
                            governance: 'كل وثيقة صادرة وكل طباعة قائمة تُسجَّل في سجل التدقيق. طباعة الأرقام السرية تُسجَّل دون القيم.'
                        },
                        {
                            code: 'SOP-STU-15',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'إسناد الشعب لمستخدم الرصد',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'الإدارة العامة',
                            targetSection: 'users',
                            targetAction: '',
                            targetLabel: 'فتح المستخدمين ↗',
                            objective: 'قصر رصد المستخدم واطلاعه على طلاب شعبة أو أكثر في فرعه.',
                            hint: 'من لم تُسند إليه شعبة يرى الفرع كله كما كان. من أُسندت إليه شعب يرى طلابها فقط في كل المقررات، ويظهر له في الكشف «تعرض طلاب شعبك فقط».',
                            warning: 'المستخدم المقيَّد بشعب لا يعتمد كشفاً فيه طلاب من خارجها، ولا يرى الطالب الذي لا شعبة له. لا تُحذف شعبة مُسندة لمستخدمين.',
                            visualFlow: [
                                { name: 'تعديل المستخدم', icon: '👤' },
                                { name: 'اختيار الشعب', icon: '📝' },
                                { name: 'حفظ', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية إدارة المستخدمين في الإدارة العامة',
                                'الشعبة موجودة ومفعَّلة'
                            ],
                            steps: [
                                'افتح «المستخدمون» واختر تعديل المستخدم.',
                                'علّم الشعب المطلوبة في خانة «الشعب» ثم احفظ.',
                                'لإرجاع المستخدم إلى الفرع كله أزل كل العلامات واحفظ.'
                            ],
                            outputs: ['مستخدم مقيَّد بشعبه في الرصد'],
                            governance: 'كل تغيير في شعب المستخدم يُسجَّل في سجل التدقيق بالقديم والجديد.'
                        },
                        {
                            code: 'SOP-STU-16',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'نموذج المقررات والقواعد للعام',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'مكتب الدراسة والامتحانات في الإدارة العامة',
                            targetSection: 'ac_editor',
                            targetAction: '',
                            targetLabel: 'فتح محرر القواعد ↗',
                            objective: 'إدخال مقررات العام وقواعدها الأساسية من ملف Excel واحد بدل إدخالها مقرراً مقرراً.',
                            hint: 'يظهر الزران في محرر القواعد عندما يكون الإصدار المختار مسودة. النموذج الذي يُنزَّل معبأ بقواعد الإصدار الحالية، وتعليماته في الورقة الثانية منه.',
                            warning: 'إن وُجد خطأ في أي صف لا يُحفظ شيء، ويظهر رقم الصف وسببه. المقرر الموجود في العام لا يتغير بالرفع، وتُضاف الناقصة فقط. لا يُنشر شيء تلقائياً.',
                            visualFlow: [
                                { name: 'تنزيل النموذج', icon: '📥' },
                                { name: 'تعبئة', icon: '📝' },
                                { name: 'رفع ومراجعة ونشر', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية تعديل القواعد في الإدارة العامة',
                                'إصدار مسودة للعام غير مغلق، وفيه قواعد افتراضية منزَّلة'
                            ],
                            steps: [
                                'افتح «محرر القواعد» واختر العام والإصدار المسودة ثم اضغط «تنزيل نموذج المقررات».',
                                'املأ الصفوف في Excel واتبع الورقة الثانية «تعليمات»، ولا تغيّر عناوين الأعمدة.',
                                'اضغط «اختيار ملف» ثم «رفع النموذج».',
                                'إن ظهر جدول أخطاء، صحّح الصفوف المذكورة في الملف وأعد الرفع.',
                                'بعد نجاح الرفع راجع القواعد في المحرر وشغّل التحقق، ثم انشر الإصدار.'
                            ],
                            outputs: ['مقررات العام الناقصة مضافة إلى المنهج', 'قواعد المقررات مكتوبة في المسودة'],
                            governance: 'كل رفع ناجح يُسجَّل في سجل التدقيق باسم الملف وبصمته وعدد المقررات والقواعد، وتُسجَّل تغييرات القواعد حقلاً حقلاً.'
                        },
                        {
                            code: 'SOP-STU-17',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'رصد كشوف مرحلة كاملة',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'موظف الرصد ومدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'رصد كل كشوف مرحلة واحدة واعتمادها وطباعتها دفعة واحدة.',
                            hint: 'الصق عمود الدرجات من Excel في أول خانة، ويبيّن عمود «المُنجَز» ما اكتمل من كل كشف.',
                            warning: 'الاعتماد يقفل الكشف ولا يُعدَّل بعده إلا بطلب فك اعتماد. إن تغيّرت قائمة الطلاب بعد فتح الكشف حدّث القائمة قبل الاعتماد.',
                            visualFlow: [
                                { name: 'فتح الكشوف', icon: '📂' },
                                { name: 'الرصد', icon: '📝' },
                                { name: 'اعتماد وطباعة', icon: '✅' }
                            ],
                            prerequisites: [
                                'صلاحية الرصد أو الاعتماد في الفرع',
                                'فترة الرصد مفتوحة'
                            ],
                            steps: [
                                'اختر العام والمرحلة والفترة في «كشوف الرصد».',
                                'اضغط «فتح كل كشوف المرحلة».',
                                'افتح كل كشف وأدخل الدرجات أو الصق عمود الدرجات من Excel في أول خانة.',
                                'راجع عمود «المُنجَز».',
                                'حدّد «كل المكتمل» واضغط «اعتماد المحدد».',
                                'اطبع «كشوف المرحلة».'
                            ],
                            outputs: ['كشوف مرحلة معتمدة ومطبوعة'],
                            governance: 'كل فتح واعتماد يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-18',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'بطاقة الفصل الأول وبطاقتا الفترتين الأولى والثانية',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'شؤون الطلاب في المعهد',
                            targetSection: 'official_documents',
                            targetAction: '',
                            targetLabel: 'فتح الوثائق والكشوف ↗',
                            objective: 'إصدار بطاقة الفصل الدراسي الأول للسنتين الأولى والثانية، وبطاقتي الفترة الأولى والفترة الثانية للسنة الثالثة (الثانية منذ 2.24.0).',
                            hint: 'في البطاقة تقدير كل مقرر. المقرر الأقل من 50% يُكتب أمامه «يحتاج إلى متابعة». لا تُكتب كلمة ناجح أو راسب. الدرجات بلا كسور والنسبة عدد صحيح، والبطاقة صفحة A4 واحدة بإطار كحلي وذهبي، والدرجة العظمى أول أعمدة الدرجات. رمز QR يفتح صفحة فيها البطاقة كاملة.',
                            warning: 'إن لم يُعتمد كشف تظهر أسماء المقررات الناقصة ولا تصدر البطاقة. الطالب الذي قُيّد بعد اعتماد الكشوف لا يكون فيها: تفتح الإدارة العامة الكشف وتضغط «إعادة إلى الفرع لإضافة طلاب»، ثم يحدّث الفرع قائمة الطلاب ويرصد درجته ويعيد الاعتماد (منذ 2.23.10).',
                            visualFlow: [
                                { name: 'التأكد من الاعتماد', icon: '✅' },
                                { name: 'اختيار الطلاب', icon: '👤' },
                                { name: 'إصدار وطباعة', icon: '🖨️' }
                            ],
                            prerequisites: [
                                'كشوف الأعمال والامتحان للفصل الأول (أو الفترة المطلوبة) معتمدة من الفرع',
                                'اسم مدير المعهد مكتوب في «الإعدادات الإدارية» ← «مسميات التوقيعات والاعتمادات» ← بطاقة «بطاقة الفصل الدراسي الأول وبطاقتا الفترتين الأولى والثانية»'
                            ],
                            steps: [
                                'تأكد أن كشوف الأعمال والامتحان معتمدة من الفرع.',
                                'افتح «الوثائق والكشوف».',
                                'اختر النوع: «بطاقة الفصل الدراسي الأول» أو «بطاقة الفترة الأولى» أو «بطاقة الفترة الثانية».',
                                'اختر الطالب، أو استعمل «إصدار بالجملة» لطلاب المرحلة.',
                                'اضغط «طباعة» أمام كل بطاقة في نتيجة الدفعة، أو اطبعها لاحقاً من «أرشيف الوثائق».',
                                'وقّعها من مدير المعهد واختمها في دائرة الختم.'
                            ],
                            outputs: ['بطاقة موقعة ومختومة'],
                            governance: 'كل وثيقة صادرة تُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-19',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تعديل درجة بعد إعلان النتيجة',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'مدير الفرع ومكتب الدراسة والامتحانات',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'تعديل درجة بعد اعتماد النتيجة أو إعلانها بالترتيب الصحيح.',
                            hint: 'تصحيح درجة تنفيذاً لتظلم مقبول لا يعيد فتح الإعلان.',
                            warning: 'تعديل الدرجة يعيد فتح الإعلان وتُغلق القوائم والوثائق حتى يُعاد الاحتساب والاعتماد والإعلان.',
                            visualFlow: [
                                { name: 'فك الاعتماد', icon: '🔓' },
                                { name: 'تعديل وإعادة اعتماد', icon: '📝' },
                                { name: 'احتساب واعتماد وإعلان', icon: '✅' }
                            ],
                            prerequisites: [
                                'درجة معتمدة تحتاج تعديلاً',
                                'سبب مكتوب للتعديل'
                            ],
                            steps: [
                                'الفرع يقدّم طلب فك اعتماد للخانة مع السبب.',
                                'المكتب يوافق.',
                                'الفرع يعدّل الدرجة ويعيد اعتماد الكشف.',
                                'يُعاد فتح الإعلان تلقائياً وتُغلق القوائم والوثائق.',
                                'المكتب أو مسؤول الامتحانات يعيد احتساب النتائج.',
                                'الفرع يطلب الاعتماد.',
                                'المكتب يعتمد بقرار جديد.',
                                'الفرع يعلن.'
                            ],
                            outputs: ['نتيجة معدّلة ومعلنة من جديد'],
                            governance: 'إعادة الفتح تُسجَّل في سجل التدقيق مع رقم القرار السابق.'
                        },
                        {
                            code: 'SOP-STU-20',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'النظرة العامة في التقارير',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'كل من له صلاحية تقارير',
                            targetSection: 'reports',
                            targetAction: '',
                            targetLabel: 'فتح التقارير ↗',
                            objective: 'معرفة حال الرصد والنتائج والترحيل من شاشة واحدة.',
                            hint: 'كل مستخدم يرى فرعه وشعبه فقط، والبطاقة التي لا صلاحية له عليها لا تظهر.',
                            warning: 'الأرقام تخص مرحلة العام الحالية ولا تغني عن التقارير المفصلة.',
                            visualFlow: [
                                { name: 'فتح التقارير', icon: '📊' },
                                { name: 'قراءة البطاقات', icon: '👀' },
                                { name: 'الوصول للتفصيل', icon: '➡️' }
                            ],
                            prerequisites: [
                                'صلاحية عرض التقارير'
                            ],
                            steps: [
                                'افتح «التقارير والإحصائيات».',
                                'اقرأ سطر مرحلة العام والفترات المفتوحة.',
                                'راجع البطاقات: تقدم الرصد، الكشوف المنتظرة، طلبات فك الاعتماد، النتائج، الإعلان، الترحيل.',
                                'اضغط «فتح» في البطاقة للوصول إلى الشاشة أو التقرير المفصل.',
                                'الإدارة العامة تضغط «عرض الفروع» لتفصيل كل فرع.'
                            ],
                            outputs: ['صورة عامة عن حال العام'],
                            governance: 'عرض التقارير لا يغيّر بيانات.'
                        },
                        {
                            code: 'SOP-STU-21',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'دليل الصفحة والفلاتر المحفوظة',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'كل مستخدمي الدراسة والامتحانات',
                            targetSection: 'study_and_exams',
                            targetAction: '',
                            targetLabel: 'فتح الدراسة والامتحانات ↗',
                            objective: 'فهم طريقة الإدخال في كل صفحة بسرعة، والرجوع إلى الصفحة كما تُركت.',
                            hint: 'الفلاتر تُحفظ لكل مستخدم على جهازه، وتظهر في رابط الصفحة فيمكن نسخه ومشاركته.',
                            warning: 'الدليل مختصر؛ التفصيل في إجراءات هذا الدليل.',
                            visualFlow: [
                                { name: 'قراءة الدليل', icon: '📘' },
                                { name: 'اختيار الفلاتر', icon: '🔎' },
                                { name: 'الرجوع للقائمة', icon: '↩️' }
                            ],
                            prerequisites: [
                                'صلاحية الصفحة المطلوبة'
                            ],
                            steps: [
                                'في أعلى كل صفحة مربع «طريقة الاستعمال» بخطوات الإدخال بالترتيب؛ اضغط «إخفاء» لطيّه، وتتذكر الصفحة ذلك.',
                                'اختر الفلاتر (العام، المرحلة، الفرع، الحالة، البحث بالاسم أو الرقم)؛ تبقى محفوظة حين تعود للصفحة.',
                                'في صفحات التفصيل (كشف الرصد، الرصد بالطالب، نتيجة طالب) اضغط زر الرجوع للعودة إلى القائمة بفلاترها.',
                                'للشرح الكامل افتح قسم الدراسة والامتحانات واضغط «دليل القسم الكامل»، وابحث فيه بكلمة.'
                            ],
                            outputs: ['إدخال أسرع وأقل خطأ'],
                            governance: 'الدليل والفلاتر لا تغيّر صلاحيات المستخدم ولا ما يراه من فروع.'
                        },
                        {
                            code: 'SOP-STU-22',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'تحديد ما يراه كل دور في قسم الدراسة والامتحانات',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'المدير العام',
                            targetSection: 'matrix',
                            targetAction: '',
                            targetLabel: 'فتح مصفوفة الصلاحيات ↗',
                            objective: 'منذ الإصدار 2.18.4 لا كلمة سر للقسم: يظهر لكل من له صلاحية في إحدى شاشاته، ويرى منها ما يملك صلاحيته فقط.',
                            hint: 'الفروع ترى: سجل القيد السنوي، كشوف الرصد، طلبات فك الاعتماد، أرقام الجلوس، الدرجات القديمة، إصدار وثيقة رسمية وأرشيف وثائق فرعها. قواعد الأعوام والمقررات والمحاكاة وتعديل القواعد والمناهج للإدارة العامة فقط.',
                            warning: 'سطر «دخول قسم الدراسة بكلمة السر» في المصفوفة لم يعد له أثر. لإخفاء شاشة عن دور ألغِ صلاحيتها التفصيلية.',
                            visualFlow: [
                                { name: 'مصفوفة الصلاحيات', icon: '🗂️' },
                                { name: 'تحديد الدور', icon: '☑️' },
                                { name: 'الصلاحيات التفصيلية', icon: '✅' }
                            ],
                            prerequisites: [
                                'حساب المدير العام'
                            ],
                            steps: [
                                'افتح «مصفوفة الصلاحيات».',
                                'راجع صلاحيات الدور في وحدات الدراسة والامتحانات (رصد الدرجات، النتائج، الوثائق...).',
                                'ألغِ ما لا يخص الدور واحفظ؛ تختفي الشاشة عنه عند فتح الصفحة من جديد.',
                                'اطلب من صاحب الدور فتح «قسم الدراسة والامتحانات» والتأكد من أنه يرى شاشاته فقط.'
                            ],
                            outputs: ['كل دور يرى شاشات القسم التي له صلاحيتها فقط'],
                            governance: 'تعديل المصفوفة مسجّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-23',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'فتح الاستعلام العام عن النتائج',
                            badge: 'عند الإعلان',
                            badgeColor: 'blue',
                            role: 'المدير العام',
                            targetSection: 'settings',
                            targetAction: '',
                            targetLabel: 'فتح الإعدادات ↗',
                            objective: 'تمكين الطالب من معرفة نتيجته المعلنة برقم جلوسه ورقمه الوطني دون مراجعة الفرع.',
                            hint: 'الصفحة لا تعرض إلا النتيجة المعلنة؛ إن أُعيد فتح الإعلان تختفي حتى يُعلن من جديد.',
                            warning: 'الصفحة للاطلاع؛ الوثيقة الرسمية تُطلب من الفرع. لكل جهاز 10 محاولات في الدقيقة، والحد العام 6000 استعلام في الدقيقة لكل الطلاب معاً، فتتحمل إقبال يوم الإعلان (منذ 2.23.2).',
                            visualFlow: [
                                { name: 'إعلان النتائج', icon: '📣' },
                                { name: 'فتح الوحدة', icon: '🔓' },
                                { name: 'نشر الرابط', icon: '🔗' }
                            ],
                            prerequisites: [
                                'حساب المدير العام',
                                'نتائج معلنة للفرع والعام'
                            ],
                            steps: [
                                'من الإعدادات الإدارية افتح مفاتيح الوحدات، وافتح «الاستعلام العام عن النتائج» مع كتابة السبب.',
                                'انشر رابط الصفحة للطلاب: عنوان المنظومة يليه /results-lookup.',
                                'يكتب الطالب رقم جلوسه ورقمه الوطني (أو رقم جواز سفره) ويضغط «عرض النتيجة».',
                                'لإيقاف الاستعلام أغلق الوحدة من المكان نفسه.'
                            ],
                            outputs: ['اطلاع الطالب على نتيجته المعلنة'],
                            governance: 'فتح الوحدة وإغلاقها مسجّلان في سجل التدقيق، والصفحة لا تغيّر أي بيانات.'
                        },
                        {
                            code: 'SOP-STU-26',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'فتح الاستعلام العام عن بطاقة الفصل الأول والفترة الأولى',
                            badge: 'عند اكتمال الرصد',
                            badgeColor: 'blue',
                            role: 'المدير العام',
                            targetSection: 'settings',
                            targetAction: '',
                            targetLabel: 'فتح الإعدادات ↗',
                            objective: 'تمكين الطالب من الاطلاع على بطاقة الفصل الدراسي الأول (السنتان الأولى والثانية) أو الفترة الأولى (السنة الثالثة) برقم قيده ورقمه الوطني.',
                            hint: 'تعرض الصفحة البطاقة كما تُطبع: المقررات، والأعمال، والامتحان، والمجموع، والتقدير، و«يحتاج إلى متابعة» لما دون النصف بعد تقريب المجموع كما في النتيجة النهائية (49.5 من 100 تُقدَّر كـ 50، منذ 2.23.1)، دون نجاح أو رسوب. لا تظهر البطاقة إلا إذا اعتُمدت كشوف كل مقرراتها؛ وإلا تظهر عبارة «لم تكتمل بعد» (منذ 2.23.0).',
                            warning: 'رقم القيد وحده لا يكفي: يلزم معه الرقم الوطني أو رقم جواز السفر، وعدد المحاولات محدود. الصفحة للاطلاع؛ البطاقة الرسمية تُطلب من الفرع.',
                            visualFlow: [
                                { name: 'اعتماد الكشوف', icon: '✅' },
                                { name: 'فتح الوحدة', icon: '🔓' },
                                { name: 'نشر الرابط', icon: '🔗' }
                            ],
                            prerequisites: [
                                'حساب المدير العام',
                                'كشوف أعمال الفصل الأول وامتحانه (أو الفترة الأولى) معتمدة من الفرع'
                            ],
                            steps: [
                                'من الإعدادات الإدارية افتح مفاتيح الوحدات، وافتح «الاستعلام العام عن بطاقة الفصل الأول والفترة الأولى» مع كتابة السبب.',
                                'انشر رابط الصفحة للطلاب: عنوان المنظومة يليه /term-card-lookup.',
                                'يكتب الطالب رقم قيده ورقمه الوطني (أو رقم جواز سفره) ويضغط «عرض البطاقة».',
                                'لإيقاف الاستعلام أغلق الوحدة من المكان نفسه.'
                            ],
                            outputs: ['اطلاع الطالب على بطاقة فصله الأول أو فترته الأولى'],
                            governance: 'فتح الوحدة وإغلاقها مسجّلان في سجل التدقيق، والصفحة لا تغيّر أي بيانات.'
                        },
                        {
                            code: 'SOP-STU-24',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'أعمال وامتحان الفترة للسنة الثالثة',
                            badge: 'كل فترة',
                            badgeColor: 'blue',
                            role: 'مكتب الدراسة والامتحانات، ثم مسؤول الامتحانات في الفرع',
                            targetSection: 'ac_editor',
                            targetAction: '',
                            targetLabel: 'فتح محرر القواعد ↗',
                            objective: 'تحديد درجة أعمال الفترة ودرجة امتحانها لكل مقرر، ثم رصد كل منهما في كشفه.',
                            hint: 'مثال لمقرر أعمال سنته 32: الفترة الأولى 6 أعمال و10 امتحان، والثانية مثلها. امتحان الفترة يُحسب ضمن أعمال السنة.',
                            warning: 'مجموع أعمال وامتحان الفترتين يجب أن يساوي كبرى أعمال السنة، وإلا لا تُنشر القواعد.',
                            visualFlow: [
                                { name: 'تحديد الدرجات', icon: '📝' },
                                { name: 'نشر القواعد', icon: '✅' },
                                { name: 'رصد الكشفين', icon: '📋' }
                            ],
                            prerequisites: [
                                'صلاحية تعديل القواعد في الإدارة العامة',
                                'فترة «أعمال الفترة» وفترة «امتحان الفترة» مفتوحتان من فترات التقييم'
                            ],
                            steps: [
                                'في «قواعد الأعوام» اضغط «إصدار جديد» (نسخة من الساري).',
                                'في «تعديل القواعد» اختر المستوى 3، واكتب لكل مقرر: أعمال الفترة الأولى، امتحان الفترة الأولى، أعمال الفترة الثانية، امتحان الفترة الثانية.',
                                'اضغط «حفظ القواعد المعدلة» ثم «تشغيل التحقق»، ثم انشر الإصدار.',
                                'في الفرع: افتح من «كشوف الرصد» كشف «أعمال الفترة الأولى» وكشف «امتحان الفترة الأولى» لكل مقرر وارصد واعتمد. وكرر ذلك للفترة الثانية في موعدها.',
                                'بعد اعتماد كشوف الفترة تصدر بطاقتها «بطاقة الفترة الأولى» أو «بطاقة الفترة الثانية» من الوثائق الرسمية.'
                            ],
                            outputs: ['قواعد منشورة فيها أعمال وامتحان لكل فترة', 'كشفان معتمدان لكل مقرر في الفترة'],
                            governance: 'نشر القواعد وكل رصد واعتماد يُسجَّل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-STU-25',
                            system: 'students',
                            systemName: 'القبول وشؤون الطلاب',
                            title: 'إضافة طلاب السنتين الثانية والثالثة ومعيدي الأولى من ملف',
                            badge: 'مؤقت',
                            badgeColor: 'amber',
                            role: 'المدير العام',
                            targetSection: 'continuing_import',
                            targetAction: '',
                            targetLabel: 'فتح الشاشة ↗',
                            objective: 'إدخال طلاب السنتين الثانية والثالثة ومعيدي السنة الأولى دفعة واحدة من ملف Excel أو CSV، حتى تُرصد درجاتهم في كشوف الدراسة والامتحانات.',
                            hint: 'الشاشة في «شؤون الطلاب» باسم «إضافة طلاب الثانية والثالثة». ملف المثال فيه طالبان معبآن.',
                            warning: 'الطالب المضاف يأخذ رقم قيد فوراً، ولا يُلغى ذلك من هذه الشاشة. المستجدون في السنة الأولى والطلاب غير الليبيين يُسجَّلون من استمارة التسجيل.',
                            visualFlow: [
                                { name: 'تعبئة القالب', icon: '📝' },
                                { name: 'فحص الملف', icon: '🔎' },
                                { name: 'استيراد', icon: '✅' }
                            ],
                            prerequisites: [
                                'حساب المدير العام',
                                'عام دراسي حالي مفتوح، والفروع والشعب معرّفة في النظام'
                            ],
                            steps: [
                                'نزّل القالب (أو المثال) وعبّئ سطراً لكل طالب. اكتب الفرع والشعبة والسنة كما في ورقة «القوائم».',
                                'اكتب «معيد» في عمود «حالة القيد» للطالب المعيد. لا يُقبل في السنة الأولى إلا المعيد، ولا يُستورد الاستثنائي ولا المستنفذ ولا الموقوف ولا الخريج.',
                                'اختر الملف واضغط «فحص الملف». الفحص لا يحفظ شيئاً، ويذكر أخطاء كل سطر.',
                                'صحّح الأخطاء في الملف نفسه، ثم اختره وافحصه مرة أخرى.',
                                'اضغط «استيراد» ثم «نعم، استورد». تُضاف الصفوف السليمة فقط، وتظهر أرقام القيد.',
                                'نزّل الأخطاء إن بقي صف لم يُضف، وصحّحه وارفعه في ملف آخر.'
                            ],
                            outputs: ['ملف لكل طالب برقم قيد وحالة مقيد', 'قيد في العام الحالي يظهر به الطالب في كشوف الرصد', 'رقم القيد السابق محفوظ مع الطالب إن كُتب'],
                            governance: 'تُطبَّق شروط التسجيل نفسها: الرقم الوطني، والحقول الإلزامية، ومنع تكرار الطالب. ولا يُطبَّق شرط العمر لأن الطلاب مقبولون من قبل، ويُرفض تاريخ الميلاد الذي يجعل العمر أقل من 10 سنوات (منذ 2.23.9). كل طالب يُسجَّل في التدقيق، والملف كله في سجل العمليات.'
                        },
                        {
                            code: 'SOP-TCH-07',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'طباعة بطاقة هوية المعلم أو الموظف',
                            badge: 'عند التعيين',
                            badgeColor: 'blue',
                            role: 'موظف شؤون المعلمين، أو من يدير حسابات المستخدمين',
                            targetSection: 'users',
                            targetAction: 'loadUsers()',
                            targetLabel: 'الانتقال لشاشة المستخدمين ↗',
                            objective: 'بطاقة تعرّف بالمعلم أو الموظف، ويمكن التأكد منها بمسح رمزها.',
                            hint: 'الصورة اختيارية: إن لم تُرفع يُطبع مكانها إطار فارغ. وظيفة الموظف تؤخذ من الصفة الوظيفية في حسابه، فإن لم تُحدد كُتب اسم دوره (منذ 2.43.0).',
                            warning: 'تصبح البطاقة غير صالحة عند مسحها إذا انتهت خدمة المعلم أو أُوقف حساب الموظف.',
                            visualFlow: [
                                { name: 'البيانات', icon: '1️⃣' },
                                { name: 'الصورة', icon: '2️⃣' },
                                { name: 'الطباعة', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'للمعلم: صلاحية الاطلاع على ملفات المعلمين. ولرفع صورته: صلاحية تعديل الملفات',
                                'للموظف: صلاحية الاطلاع على المستخدمين. ولرفع صورته: صلاحية إدارة المستخدمين'
                            ],
                            steps: [
                                'للمعلم افتح ملفه واضغط «بطاقة الهوية». وللموظف افتح «المستخدمون» واضغط رمز البطاقة أمام اسمه.',
                                'راجع الاسم والوظيفة وجهة العمل، وصحّحها من الملف أو الحساب إن لزم.',
                                'اختر الصورة من «إضافة الصورة»، فتُحفظ وتظهر على البطاقة.',
                                'اضغط «طباعة» واختر ورق A6، ثم وقّع البطاقة واختمها.'
                            ],
                            outputs: ['بطاقة هوية بحجم A6 عليها رمز تحقق'],
                            governance: 'تغيير الصورة مسجل باسم من نفذه. صفحة التحقق لا تعرض رقم الهوية ولا الصورة.'
                        },
                        {
                            code: 'SOP-TCH-06',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'توثيق تقرير التوجيه الفني أو الميداني',
                            badge: 'بعد كل زيارة',
                            badgeColor: 'blue',
                            role: 'مكتب التوجيه التربوي / قسم شؤون المعلمين بالإدارة العامة',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'حفظ نتيجة زيارة الموجه للمعلم أو للمعهد، والرجوع إليها عند المتابعة.',
                            hint: 'التوجيه الفني لزيارة معلم وله تقدير، والميداني لزيارة معهد بلا تقدير. التبويب باسم «التوجيه» داخل قسم شؤون المعلمين (منذ 2.38.0).',
                            warning: 'لا يُعدَّل التقرير بعد حفظه. إن وُجد خطأ يُلغى بسبب مكتوب ويُسجَّل تقرير غيره.',
                            visualFlow: [
                                { name: 'الزيارة', icon: '1️⃣' },
                                { name: 'التسجيل', icon: '2️⃣' },
                                { name: 'الطباعة', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية تسجيل تقارير التوجيه الفني والميداني',
                                'أن يكون المعلم مسجلاً في الفرع إن كانت الزيارة فنية'
                            ],
                            steps: [
                                'افتح «قسم شؤون المعلمين» ثم تبويب «التوجيه» ثم «تقرير جديد».',
                                'اختر الفرع والنوع وتاريخ الزيارة، واكتب اسم الموجه.',
                                'اكتب الملاحظات والتوصيات، وأرفق التقرير الموقّع إن وُجد، ثم احفظ.',
                                'لحصر الزيارات في شهر أو فترة افتح «التقارير» ثم «التوجيه الفني والميداني».'
                            ],
                            outputs: [
                                'تقرير توجيه محفوظ يُطبع بترويسة المعهد',
                                'كشف بالزيارات وتقديراتها يُصدَّر إلى Excel'
                            ],
                            governance: 'يرى الفرع تقارير فرعه فقط. والتسجيل والإلغاء وفتح الملف المرفق مسجلة في التدقيق.'
                        },
                        {
                            code: 'SOP-TCH-01',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'تسجيل معلم وإكمال ملفه',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'موظف شؤون المعلمين بالفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'إنشاء ملف واحد لكل معلم فيه بياناته ومؤهلاته ومستنداته.',
                            hint: 'القسم في القائمة الجانبية باسم «قسم شؤون المعلمين»، ثم «المعلمون». لتسجيل عدد كبير استعمل «استيراد من Excel».',
                            warning: 'رقم الهوية لا يتكرر في كل المعاهد. إذا كان للمعلم ملف في فرع آخر فاطلب نقله أو تكليفه إضافياً، ولا تسجله من جديد.',
                            visualFlow: [
                                { name: 'رقم الهوية', icon: '1️⃣' },
                                { name: 'البيانات', icon: '2️⃣' },
                                { name: 'المستندات', icon: '3️⃣' },
                                { name: 'التوثيق', icon: '4️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية «إضافة المعلمين وتعديل ملفاتهم ومستنداتهم»',
                                'إثبات هوية المعلم ومؤهله وقرار تعيينه أو عقده'
                            ],
                            steps: [
                                'افتح «المعلمون» ثم «إضافة معلم».',
                                'اكتب الجنسية ورقم الهوية، ويخبرك النظام إن كان له ملف.',
                                'أكمل البيانات واحفظ، فيأخذ المعلم رقم ملف.',
                                'من ملف المعلم أضف المؤهلات والدورات، وارفع المستندات.',
                                'تراجع الإدارة العامة الملف وتوثقه. تعديل الاسم أو الهوية أو تاريخ الميلاد أو الجنسية بعد ذلك يلغي التوثيق حتى يُراجع من جديد.'
                            ],
                            outputs: [
                                'ملف للمعلم برقم ثابت',
                                'ملف قابل للطباعة'
                            ],
                            governance: 'كل تعديل على البيانات يُطلب له سبب ويُسجل في سجل التدقيق. لا يُحذف ملف معلم، بل تُنهى خدمته ويبقى ملفه.'
                        },
                        {
                            code: 'SOP-TCH-02',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'نقل معلم أو تكليفه في فرع إضافي',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'الفرع المرسل، الإدارة العامة، الفرع المستقبل',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'نقل المعلم بين الفروع أو تكليفه في أكثر من فرع بقرار من الإدارة العامة.',
                            hint: 'تجد ما ينتظر قرارك في «النقل والتكليف» ← «بانتظار قرارك».',
                            warning: 'عند تنفيذ النقل تتوقف حصص المعلم وإسناده في الفرع القديم، ويعرض النظام عددها قبل التأكيد.',
                            visualFlow: [
                                { name: 'الطلب', icon: '1️⃣' },
                                { name: 'الإدارة العامة', icon: '2️⃣' },
                                { name: 'الفرع المستقبل', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'المعلم على رأس العمل، وليس له طلب مفتوح',
                                'للنقل فقط: استقبال طلبات النقل من الفروع مفعل'
                            ],
                            steps: [
                                'النقل: يقدم الفرع الأساسي الطلب ويكتب السبب، ثم توافق الإدارة العامة، ثم يقبل الفرع المستقبل المعلم («قبول المعلم»).',
                                'التكليف الإضافي: يقدم الفرع الذي يحتاج المعلم الطلب برقم هويته، وينفذ بموافقة الإدارة العامة.',
                                'إنهاء التكليف: يطلبه أحد الفرعين، وينفذ بموافقة الإدارة العامة.',
                                'تستطيع الإدارة العامة تنفيذ أي منها مباشرة دون طلب.',
                                'اطبع قرار النقل من سطر الطلب.'
                            ],
                            outputs: [
                                'تغيير فرع المعلم وحفظ تاريخ عمله في كل فرع',
                                'وثيقة نقل للطباعة'
                            ],
                            governance: 'رفض الطلب وإلغاؤه بسبب مكتوب، وكل خطوة في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-TCH-03',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'إعداد جدول الحصص',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'موظف شؤون المعلمين بالفرع أو مدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'بناء جدول أسبوعي لكل فصل دون تعارض.',
                            hint: 'رتب العمل هكذا: أوقات الحصص، ثم الفصول، ثم الإسناد، ثم الجدول.',
                            warning: 'تعديل الجدول يسري من اليوم، ولا يغير الأيام الماضية.',
                            visualFlow: [
                                { name: 'أوقات الحصص', icon: '1️⃣' },
                                { name: 'الفصول', icon: '2️⃣' },
                                { name: 'الإسناد', icon: '3️⃣' },
                                { name: 'الجدول', icon: '4️⃣' }
                            ],
                            prerequisites: [
                                'مقررات العام الدراسي مضافة في الخطة الدراسية',
                                'المعلمون مسجلون في الفرع'
                            ],
                            steps: [
                                'من «الإعدادات» اضبط أوقات الحصص في الفرع.',
                                'من «الفصول والإسناد» أضف الفصول، ثم أسند كل مقرر إلى معلم مع عدد حصصه في الأسبوع.',
                                'من «جداول الحصص» اختر الفصل، واضغط الخانة الفارغة لاختيار المقرر والمعلم.',
                                'إذا كان المعلم مشغولاً يذكر النظام السبب، ولو كانت حصته في فرع آخر.',
                                'اطبع جدول الفصل أو المعلم أو جداول الفرع كلها.'
                            ],
                            outputs: [
                                'جدول لكل فصل ولكل معلم',
                                'تقرير نصاب المعلمين والمقررات بلا معلم'
                            ],
                            governance: 'لا يقبل النظام حصتين لمعلم واحد أو لفصل واحد في الوقت نفسه.'
                        },
                        {
                            code: 'SOP-TCH-04',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'تسجيل حضور المعلمين وتكليف معلم الاحتياط',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'موظف شؤون المعلمين بالفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'تسجيل حضور اليوم وتغطية حصص الغائبين.',
                            hint: 'جهز «جدول الاحتياط» مسبقاً ليظهر معلمو الاحتياط أول القائمة.',
                            warning: 'لا يُسجل الحضور في العطل ولا لتاريخ قادم.',
                            visualFlow: [
                                { name: 'الحضور', icon: '1️⃣' },
                                { name: 'حصص الغائبين', icon: '2️⃣' },
                                { name: 'البديل', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'جدول الحصص معد'
                            ],
                            steps: [
                                'افتح «الحضور» واختر حالة كل معلم ثم احفظ.',
                                'افتح «حصص الاحتياط»: تظهر حصص المعلمين الغائبين في ذلك اليوم.',
                                'اختر البديل لكل حصة. تظهر أسماء المعلمين غير المشغولين فقط.',
                                'في آخر اليوم سجل هل نُفذت الحصة أم لم تُنفذ.',
                                'اطبع كشف حصص الاحتياط وكشف الحضور الشهري عند الحاجة.'
                            ],
                            outputs: [
                                'كشف حضور شهري',
                                'كشف حصص الاحتياط'
                            ],
                            governance: 'كل حفظ وتكليف مسجل باسم من قام به.'
                        },
                        {
                            code: 'SOP-TCH-05',
                            system: 'teachers',
                            systemName: 'شؤون المعلمين',
                            title: 'تقارير شؤون المعلمين وإعدادات القسم',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'الإدارة العامة، مدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'استخراج تقارير المعلمين وضبط النصاب وباب النقل.',
                            hint: 'كل تقرير يُعرض على الشاشة ويُصدر إلى Excel ويُطبع.',
                            warning: 'تقارير الفرع تخص معلميه فقط.',
                            visualFlow: [
                                { name: 'التقرير', icon: '1️⃣' },
                                { name: 'التصفية', icon: '2️⃣' },
                                { name: 'الطباعة أو Excel', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية «تقارير المعلمين»'
                            ],
                            steps: [
                                'افتح «التقارير» واختر التقرير.',
                                'حدد الفرع أو العام أو الشهر حسب التقرير.',
                                'اطبع التقرير أو صدره إلى Excel.',
                                'من «الإعدادات» تحدد الإدارة العامة النصاب الأسبوعي العام، وتفتح باب طلبات النقل أو تغلقه.',
                                'يفتح المدير العام القسم للفروع من شاشة وحدات النظام؛ وقبل ذلك يراه وحده.'
                            ],
                            outputs: [
                                'تقارير المعلمين والنصاب والحضور والنقل'
                            ],
                            governance: 'تغيير الإعدادات وتصدير القوائم مسجلان في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-UI-02',
                            system: 'monitoring',
                            systemName: 'مراقبة العمليات',
                            title: 'قراءة لوحة المؤشرات',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'الإدارة العامة ومدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة المؤشرات ↗',
                            objective: 'معرفة ما ينتظر الإجراء، والفروع المتأخرة في رصد الدرجات.',
                            hint: 'الأرقام تُحفظ خمس دقائق. اضغط «تحديث» لتراها الآن.',
                            warning: 'التقدّم محسوب من الكشوف المفتوحة. الفرع الذي لم يفتح كشوفه يظهر أولاً.',
                            visualFlow: [
                                { name: 'ينتظر الإجراء', icon: '1️⃣' },
                                { name: 'جدول الفروع', icon: '2️⃣' },
                                { name: 'الفترات المفتوحة', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية عرض الفروع أو عرض الفترات'
                            ],
                            steps: [
                                'ابدأ بقائمة «ينتظر الإجراء»، واضغط السطر لفتح شاشته.',
                                'في جدول «الفروع» يظهر الفرع الأقل إدخالاً للدرجات أولاً. اضغط عنوان العمود لترتيبه بالطلبة أو الكشوف المعتمدة.',
                                'اضغط اسم الفرع لفتح كشوفه.',
                                'في «بيانات ناقصة في ملفات الطلبة» اضغط «عرض النواقص» لمعرفة الطلبة المعنيين.',
                                'راجع «الفترات المفتوحة» لمعرفة الأيام الباقية قبل الإغلاق.'
                            ],
                            outputs: [
                                'قائمة بما يحتاج إلى متابعة اليوم'
                            ],
                            governance: 'مدير الفرع يرى أرقام فرعه فقط.'
                        },
                        {
                            code: 'SOP-UI-01',
                            system: 'settings',
                            systemName: 'الإعدادات',
                            title: 'تغيير ألوان النظام وخطه',
                            badge: 'أساسي',
                            badgeColor: 'blue',
                            role: 'من يملك صلاحية تعديل الإعدادات الإدارية',
                            targetSection: 'themes',
                            targetAction: '',
                            targetLabel: 'المظهر والخطوط ↗',
                            objective: 'تغيير ألوان النظام وخطه وحجم نصه لكل المستخدمين.',
                            hint: 'الاختيار يظهر لك وحدك حتى تضغط «حفظ للجميع».',
                            warning: 'المطبوعات الرسمية لا تتغير ألوانها ولا خطها.',
                            visualFlow: [
                                { name: 'الاختيار', icon: '1️⃣' },
                                { name: 'المعاينة', icon: '2️⃣' },
                                { name: 'الحفظ للجميع', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية تعديل الإعدادات الإدارية'
                            ],
                            steps: [
                                'افتح «المظهر والخطوط» من القائمة الجانبية.',
                                'اختر لونين جاهزين، أو حدد لون الروابط والأيقونات ولون الأزرار والعناوين.',
                                'اختر الخط وحجم النص.',
                                'تنقّل بنظرك في الشاشة لترى النتيجة، ثم اضغط «حفظ للجميع»، أو «تراجع» للعودة إلى المحفوظ.',
                                'يظهر الاختيار لبقية المستخدمين عند فتح الصفحة التالية.',
                                'للعودة إلى الشكل الأول اضغط «الألوان والخط الأصليان» ثم احفظ.'
                            ],
                            outputs: [
                                'ألوان وخط واحد في كل شاشات النظام'
                            ],
                            governance: 'كل حفظ مسجل في سجل التدقيق بالقيمة السابقة والجديدة.'
                        },
                        {
                            code: 'SOP-CTL-01',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'توزيع الطلبة على القاعات وتشكيل اللجان',
                            badge: 'دوري',
                            badgeColor: 'teal',
                            role: 'مسؤول امتحانات الفرع / الإدارة العامة',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'تحديد قاعة كل طالب ومكانه، وتشكيل لجان المراقبة والتصحيح لكل امتحان.',
                            hint: 'القاعات تُضاف مرة واحدة وتبقى لكل الامتحانات. من يُضاف بعد التوزيع يأخذ مكاناً خالياً عند الضغط على «توزيع الطلبة» مرة أخرى.',
                            warning: 'إلغاء التوزيع يُبطل البطاقات والكشوف المطبوعة، فلا تستعمله بعد تسليم البطاقات إلا لإعادة التوزيع كله.',
                            visualFlow: [
                                { name: 'القاعات', icon: '1️⃣' },
                                { name: 'التوزيع', icon: '2️⃣' },
                                { name: 'اللجان', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية marks.seats_branch أو marks.seats_central',
                                'أرقام الجلوس صادرة، وأرقام الدبلوم مرسلة إلى الفرع'
                            ],
                            steps: [
                                'افتح «القاعات واللجان» واختر العام والامتحان. الإدارة العامة تختار الفرع أيضاً.',
                                'أضف كل قاعة باسمها وسعتها.',
                                'حدّد القاعات المستعملة ثم اضغط «توزيع الطلبة». تذكر الرسالة من بقي بلا مكان ومن لا رقم جلوس له.',
                                'في فرع يجمع الطلاب والطالبات تأخذ كل قاعة جنساً واحداً. لتحديد قاعات كل جنس وزّع الطلاب ثم الطالبات من اختيار «الطلبة».',
                                'لنقل طالب افتح «الطلبة» واختر له قاعة أخرى.',
                                'من «اللجان» أضف لجنة المراقبة برئيسها وأعضائها وملاحظي القاعات، ولجنة التصحيح لكل مقرر أو لكل المقررات.'
                            ],
                            outputs: [
                                'قاعة ومكان لكل طالب',
                                'لجان المراقبة والتصحيح'
                            ],
                            governance: 'حفظ القاعات واللجان وكل توزيع ونقل وإلغاء مسجل في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-CTL-02',
                            system: 'marks',
                            systemName: 'رصد الدرجات والاعتماد',
                            title: 'طباعة بطاقات الجلوس والمحاضر والأظرف',
                            badge: 'دوري',
                            badgeColor: 'teal',
                            role: 'مسؤول امتحانات الفرع / الإدارة العامة',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'فتح لوحة التحكم ↗',
                            objective: 'إخراج أوراق الامتحان من التوزيع المحفوظ.',
                            hint: 'اختر مقرراً واحداً ليُطبع التاريخ والوقت على الظرف والمحضر. عند طباعة كل المقررات يبقيان فارغين.',
                            warning: 'اطبع البطاقات بعد انتهاء التوزيع. إذا نُقل الطالب بعد الطباعة فأعد طباعة بطاقته.',
                            visualFlow: [
                                { name: 'التوزيع', icon: '1️⃣' },
                                { name: 'الاختيار', icon: '2️⃣' },
                                { name: 'الطباعة', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'توزيع الطلبة على القاعات',
                                'لجان المراقبة والتصحيح لتظهر أسماؤها في المحاضر'
                            ],
                            steps: [
                                'افتح «القاعات واللجان» ثم «الطباعة».',
                                'اختر المطبوع: بطاقات الجلوس (وفيها صورة الطالب من ملفه)، أو كشف القاعة، أو تشكيل اللجان، أو أظرف الأسئلة وكراسات الإجابة، أو المحاضر.',
                                'حدّد القاعة أو المرحلة أو المقرر عند الحاجة، ثم اضغط «فتح للطباعة».',
                                'للتحقق من بطاقة افتح رمزها بكاميرا الهاتف. تظهر صفحة باسم الطالب ورقم جلوسه وقاعته، أو رسالة أن البطاقة غير صالحة.',
                                'تُملأ أعداد الحاضرين والغائبين والأوراق باليد يوم الامتحان، ثم توقّع اللجنة المحضر.'
                            ],
                            outputs: [
                                'بطاقات جلوس برمز QR',
                                'كشوف القاعات وتشكيل اللجان',
                                'أظرف الأسئلة وكراسات الإجابة',
                                'محاضر فتح الأظرف وسير الامتحان والتسليم'
                            ],
                            governance: 'كل طباعة مسجلة في سجل التدقيق.'
                        },
                        {
                            code: 'SOP-VID-01',
                            system: 'videos',
                            systemName: 'الفيديوهات',
                            title: 'رفع فيديو ومتابعة مشاهدته',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'المكتب الإعلامي / من يمنحه المدير العام صلاحية الرفع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'نشر فيديو تعليمي أو تدريبي للموظفين ومعرفة من شاهده وكم أكمل منه.',
                            hint: 'القسم في القائمة الجانبية باسم «الفيديوهات» (منذ 2.33.0). إذا انقطع الرفع فافتح الفيديو من «الإدارة» واختر الملف نفسه، فيكمل من حيث توقف.',
                            warning: 'احتفظ بالملف الأصلي عندك: الفيديوهات لا تدخل في النسخة الاحتياطية اليومية.',
                            visualFlow: [
                                { name: 'البيانات', icon: '1️⃣' },
                                { name: 'اختيار الملف', icon: '2️⃣' },
                                { name: 'الرفع', icon: '3️⃣' },
                                { name: 'المتابعة', icon: '4️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية رفع الفيديوهات وتعديلها',
                                'ملف MP4 لا يزيد على 200 ميغابايت'
                            ],
                            steps: [
                                'افتح «الفيديوهات» ثم «فيديو جديد».',
                                'اكتب العنوان والوصف، واختر المقرر أو «تدريب للموظفين».',
                                'اختر ملف الفيديو، واختر صورة غلاف إن أردت؛ وإلا أُخذت لقطة من الفيديو.',
                                'اضغط «حفظ ورفع» ولا تغلق الصفحة حتى يكتمل الرفع.',
                                'من «الإدارة» تابع المشاهدات ونسبة الإكمال والمساحة المستعملة.',
                                'لإيقاف فيديو افتح «تعديل» وأزل علامة «معروض للموظفين».'
                            ],
                            outputs: [
                                'فيديو معروض للموظفين',
                                'مؤشرات المشاهدة لكل فيديو'
                            ],
                            governance: 'الفيديو لا يُحذف، بل يُوقف عرضه. وإخفاء التعليق مسجل باسم من أخفاه.'
                        },
                        {
                            code: 'SOP-VID-02',
                            system: 'videos',
                            systemName: 'الفيديوهات',
                            title: 'مشاهدة الفيديوهات والتعليق عليها',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'جميع الموظفين',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'الوصول إلى الشرح المطلوب ومشاهدته.',
                            hint: 'مربع البحث يبحث في العنوان والوصف، وقائمة التصنيف تعرض سنة دراسية كاملة أو مقرراً واحداً.',
                            warning: 'يظهر تعليقك باسمك لكل الموظفين.',
                            visualFlow: [
                                { name: 'البحث', icon: '1️⃣' },
                                { name: 'المشاهدة', icon: '2️⃣' },
                                { name: 'التعليق', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية مشاهدة الفيديوهات'
                            ],
                            steps: [
                                'افتح «الفيديوهات» من القائمة الجانبية.',
                                'اختر التصنيف أو اكتب كلمة من العنوان.',
                                'افتح الفيديو واضغط زر التشغيل.',
                                'اضغط «أعجبني» أو اكتب تعليقك تحت الفيديو.',
                                'تجد فيديوهات من المقرر نفسه أو السنة نفسها تحت «ذات صلة».'
                            ],
                            outputs: [
                                'نسبة ما شاهدته من كل فيديو'
                            ],
                            governance: 'تُحسب المشاهدة من الدقائق التي عُرضت فعلاً، لا من الانتقال إلى نهاية الفيديو.'
                        },
                        {
                            code: 'SOP-TSK-01',
                            system: 'tasks',
                            systemName: 'لوحة المهام',
                            title: 'إسناد مهمة ومتابعتها',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'المدير العام / مدير الفرع للإسناد، وكل موظف لمهامه',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'معرفة المطلوب من كل موظف وموعده وما أُنجز منه.',
                            hint: 'اللوحة في القائمة الجانبية باسم «لوحة المهام» (منذ 2.40.0). والرقم بجانبها عدد مهامك المفتوحة.',
                            warning: 'كل موظفي الفرع يرون لوحته، فلا تكتب فيها ما لا يصح أن يطلعوا عليه.',
                            visualFlow: [
                                { name: 'الإضافة', icon: '1️⃣' },
                                { name: 'التنفيذ', icon: '2️⃣' },
                                { name: 'الإقفال', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية إضافة المهام وإسنادها لمن يضيفها',
                                'أن يكون للمكلف حساب في النظام'
                            ],
                            steps: [
                                'افتح «لوحة المهام» ثم «إضافة مهمة»، واكتبها واختر المكلف والموعد.',
                                'لإرسال مهمة إلى فرع تختار الإدارة العامة لوحة الفرع أولاً ثم تضيفها، ومدير الفرع يختار من ينفذها.',
                                'ينقل المكلف مهمته إلى «قيد التنفيذ» ثم «للمراجعة»، بالسحب أو من قائمة «نقل إلى».',
                                'يراجعها المدير وينقلها إلى «منجزة»، أو يعيدها إلى «قيد التنفيذ».'
                            ],
                            outputs: [
                                'لوحة بالمهام المفتوحة والمتأخرة والمنجزة'
                            ],
                            governance: 'المهمة لا تُحذف بل تُلغى بسبب. ولا يعدّل الفرع مهمة الإدارة العامة ولا يلغيها. والإضافة والتعديل والنقل والإلغاء مسجلة في التدقيق.'
                        },
                        {
                            code: 'SOP-WHS-01',
                            system: 'warehouse',
                            systemName: 'المخازن والجرد',
                            title: 'تسجيل الأصناف وأذونات المخزن',
                            badge: 'عند كل حركة',
                            badgeColor: 'blue',
                            role: 'أمين المخزن المركزي / مدير الفرع لمخزن فرعه',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'أن يطابق الرصيد المسجل ما في المخزن.',
                            hint: 'القسم في القائمة الجانبية باسم «المخازن والجرد» (منذ 2.39.0). صلاحية المخزن المركزي يمنحها المدير العام من مصفوفة الصلاحيات.',
                            warning: 'لا يُعدَّل الإذن بعد تسجيله. إن وُجد خطأ يُلغى بسبب مكتوب ويُسجَّل غيره.',
                            visualFlow: [
                                { name: 'الصنف', icon: '1️⃣' },
                                { name: 'الملصق', icon: '2️⃣' },
                                { name: 'الإذن', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية المخزن المركزي أو مخزن الفرع',
                                'طابعة للملصقات إن لم يكن على الصنف باركود من المصنع'
                            ],
                            steps: [
                                'افتح «الأصناف» وأضف الصنف. مرّر قارئ الباركود على العبوة، أو اترك الخانة فارغة ليعطيه النظام رقماً.',
                                'اطبع الملصقات والصقها على الأصناف التي أخذت رقماً من النظام.',
                                'من «الأذونات» اختر توريد أو صرف أو تحويل، واكتب الكميات، ثم اطبع الإذن ووقّعه.',
                                'عند وصول تحويل افتح الإذن وعُدّ ما وصل ثم اضغط «تأكيد الاستلام». إن نقص شيء فلا تؤكده، واطلب من المرسل إلغاءه وكتابة إذن صحيح.'
                            ],
                            outputs: [
                                'إذن مطبوع بخانات التوقيع',
                                'رصيد كل مخزن وبطاقة حركة لكل صنف'
                            ],
                            governance: 'يدير الفرع مخزنه فقط. وكل إذن وإلغاء واستلام مسجل باسم من نفذه.'
                        },
                        {
                            code: 'SOP-WHS-02',
                            system: 'warehouse',
                            systemName: 'المخازن والجرد',
                            title: 'الجرد الدوري بالباركود',
                            badge: 'دوري',
                            badgeColor: 'blue',
                            role: 'أمين المخزن المركزي / مدير الفرع لمخزن فرعه',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'مطابقة ما في المخزن بالرصيد المسجل وتسجيل الفروق بأسبابها.',
                            hint: 'يعمل قارئ USB على كل جهاز. زر الكاميرا يظهر في متصفح كروم على أندرويد فقط.',
                            warning: 'لا يقبل المخزن أذونات ما دام الجرد مفتوحاً.',
                            visualFlow: [
                                { name: 'البدء', icon: '1️⃣' },
                                { name: 'المسح', icon: '2️⃣' },
                                { name: 'الاعتماد', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'الأصناف مسجلة وعليها ملصقات الباركود',
                                'قارئ باركود أو هاتف بكاميرا'
                            ],
                            steps: [
                                'افتح «الجرد» واختر المخزن ثم اضغط «بدء جرد».',
                                'مرّر القارئ على كل قطعة، فتزيد كل قراءة واحداً. وللكميات الكبيرة اكتب العدد في خانته.',
                                'اكتب صفراً لكل صنف له رصيد ولم تجده.',
                                'اكتب سبب كل فرق ثم اضغط «اعتماد الجرد»، واطبع الكشف ووقّعه.'
                            ],
                            outputs: [
                                'كشف جرد مطبوع بالفروق وأسبابها',
                                'رصيد معدّل حسب المعدود'
                            ],
                            governance: 'لا يُعدَّل الجرد بعد اعتماده. ولا يُلغى إذن جُرد أحد أصنافه بعد تسجيله.'
                        },
                        {
                            code: 'SOP-DBK-01',
                            system: 'digital_books',
                            systemName: 'المكتبة الرقمية',
                            title: 'إضافة وثيقة إلى المكتبة الرقمية واعتمادها',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'مكتب الدراسة والامتحانات وقسم المناهج للرفع / المدير العام ومكتب الشؤون التعليمية للاعتماد',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'حفظ الكتب والمذكرات والمناهج والقرارات واللوائح في مكان واحد، وإتاحة النسخة المعتمدة للموظفين.',
                            hint: 'القسم في القائمة الجانبية باسم «المكتبة الرقمية»، وكان اسمه «الكتب الرقمية» قبل 2.41.0.',
                            warning: 'أي تعديل على وثيقة معتمدة يخفيها عن الموظفين حتى تُعتمد من جديد.',
                            visualFlow: [
                                { name: 'الرفع', icon: '1️⃣' },
                                { name: 'المراجعة', icon: '2️⃣' },
                                { name: 'الاعتماد', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية رفع وثائق المكتبة، أو صلاحية اعتمادها',
                                'ملف PDF لا يزيد على 10 ميغابايت'
                            ],
                            steps: [
                                'افتح «المكتبة الرقمية» ثم «إضافة».',
                                'اختر النوع والتصنيف، واكتب العنوان، وللكتاب والمذكرة اختر المقرر، وللقرار واللائحة اكتب الرقم وتاريخ الإصدار.',
                                'إن كانت الوثيقة لا تخص الفروع فعلّم «للإدارة العامة فقط».',
                                'يضغط المعتمد عنوان الوثيقة ثم «قراءة» ويراجعها، ثم يضغط «اعتماد».',
                                'لإخفاء وثيقة عن الموظفين اضغط «إيقاف».'
                            ],
                            outputs: [
                                'وثيقة معتمدة ومصنفة يجدها الموظفون بالبحث'
                            ],
                            governance: 'الوثيقة لا تُحذف بل تُوقف. والرفع والاعتماد والإيقاف مسجلة باسم من نفذها، والملفات محفوظة مشفرة.'
                        },
                        {
                            code: 'SOP-DBK-02',
                            system: 'digital_books',
                            systemName: 'المكتبة الرقمية',
                            title: 'تنظيم تصنيفات المكتبة ومتابعة استخدامها',
                            badge: 'عند الحاجة',
                            badgeColor: 'blue',
                            role: 'من يملك صلاحية رفع وثائق المكتبة أو اعتمادها',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'سهولة الوصول إلى الوثائق ومعرفة ما يُستعمل منها ومن اطلع عليها.',
                            hint: 'التصنيف ثلاثة مستويات، مثل: القرارات واللوائح / اللوائح / لوائح الامتحانات.',
                            warning: 'القراءة في المتصفح تتيح حفظ الملف، فلا ترفع للفروع وثيقة لا يصح تداولها.',
                            visualFlow: [
                                { name: 'التصنيف', icon: '1️⃣' },
                                { name: 'المتابعة', icon: '2️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية رفع وثائق المكتبة أو اعتمادها'
                            ],
                            steps: [
                                'من «التصنيفات» أضف تصنيفاً أو غيّر اسمه أو أوقفه.',
                                'من «الاستخدام» اختر المدة لترى مرات القراءة والتنزيل لكل شهر ولكل وثيقة.',
                                'اضغط عنوان الوثيقة في الجدول لترى من فتحها أو نزّلها ومتى.'
                            ],
                            outputs: [
                                'تصنيف واضح للوثائق',
                                'معدلات القراءة والتنزيل وسجل الاطلاع'
                            ],
                            governance: 'كل قراءة وتنزيل يُسجَّل باسم الحساب ووقته، ولا يُحذف السجل.'
                        },
                        {
                            code: 'SOP-BKS-01',
                            system: 'books',
                            systemName: 'مخزن الكتب المدرسية',
                            title: 'توريد الكتب وصرفها للفروع',
                            badge: 'موسمي',
                            badgeColor: 'blue',
                            role: 'أمين المخزن المركزي بالإدارة العامة',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'تسجيل ما وصل من المطبعة وإرساله إلى الفروع بإذن صرف.',
                            hint: 'المخزن في القائمة الجانبية باسم «مخزن الكتب المدرسية» (منذ 2.32.0). صلاحية المخزن المركزي يمنحها المدير العام من مصفوفة الصلاحيات.',
                            warning: 'الإذن يُلغى قبل أن يؤكد الفرع استلامه فقط، وتعود الكتب إلى المخزن المركزي.',
                            visualFlow: [
                                { name: 'قائمة الكتب', icon: '1️⃣' },
                                { name: 'التوريد', icon: '2️⃣' },
                                { name: 'إذن الصرف', icon: '3️⃣' },
                                { name: 'الطباعة', icon: '4️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية المخزن المركزي للكتب',
                                'أسماء الموقّعين تحت «إذن صرف كتب مدرسية» في «مسميات التوقيعات والاعتمادات»'
                            ],
                            steps: [
                                'من «قائمة الكتب» اضغط «إضافة كتاب لكل مقرر ناقص»، ثم عدّل العناوين.',
                                'من «التوريد» اكتب المورّد ورقم الإيصال وعدد كل كتاب وصل.',
                                'من «أذونات الصرف» اضغط «إذن صرف جديد»، واختر الفرع واكتب الأعداد.',
                                'اطبع الإذن وأرسله مع الكتب ليوقّعه المستلم.',
                                'تابع الأذونات التي لم يؤكد الفرع استلامها من صفحة «الأرصدة».'
                            ],
                            outputs: [
                                'رصيد المخزن المركزي',
                                'إذن صرف مطبوع لكل فرع'
                            ],
                            governance: 'كل حركة مسجلة باسم من سجّلها، ولا تُعدّل ولا تُحذف. الخطأ في العدد يُصحح بالجرد مع سببه.'
                        },
                        {
                            code: 'SOP-BKS-02',
                            system: 'books',
                            systemName: 'مخزن الكتب المدرسية',
                            title: 'استلام الكتب في الفرع وتسليمها للطلبة',
                            badge: 'موسمي',
                            badgeColor: 'blue',
                            role: 'مدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'إدخال الكتب إلى رصيد الفرع ومعرفة من استلم من الطلبة.',
                            hint: 'في صفحة التسليم مربع رأس العمود يؤشر كتاباً لكل الطلبة، ومربع أول الصف يؤشر كل الكتب لطالب.',
                            warning: 'عُدّ الكتب قبل تأكيد الاستلام؛ لا يُعدّل التأكيد بعد تسجيله، ويصحح ما بعده بالجرد.',
                            visualFlow: [
                                { name: 'عدّ الكتب', icon: '1️⃣' },
                                { name: 'تأكيد الاستلام', icon: '2️⃣' },
                                { name: 'التأشير', icon: '3️⃣' },
                                { name: 'كشف الاستلام', icon: '4️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية مخزن كتب الفرع',
                                'طلبة مقيدون في العام الدراسي'
                            ],
                            steps: [
                                'افتح «أذونات الصرف» ثم الإذن الذي وصلت كتبه.',
                                'اكتب ما وصل فعلاً من كل كتاب، وسبب أي نقص، ثم اضغط «تأكيد الاستلام».',
                                'افتح «التسليم للطلبة» واختر السنة الدراسية.',
                                'أشّر أمام كل طالب على ما يستلمه، ثم اضغط «تسجيل التسليم».',
                                'اطبع كشف الاستلام ليوقّعه الطلبة.',
                                'إذا أشّرت خطأ فاضغط علامة ✓ واكتب سبب الإلغاء.'
                            ],
                            outputs: [
                                'رصيد الفرع',
                                'كشف استلام للتوقيع'
                            ],
                            governance: 'لا يُسلَّم الكتاب للطالب مرتين في العام نفسه، ولو انتقل من فرع إلى آخر.'
                        },
                        {
                            code: 'SOP-BKS-03',
                            system: 'books',
                            systemName: 'مخزن الكتب المدرسية',
                            title: 'جرد الكتب ومعرفة النقص',
                            badge: 'دوري',
                            badgeColor: 'blue',
                            role: 'أمين المخزن / مدير الفرع',
                            targetSection: 'dashboard',
                            targetAction: '',
                            targetLabel: 'لوحة التحكم ↗',
                            objective: 'مطابقة الرصيد بالموجود، ومعرفة ما يلزم طباعته قبل بدء العام.',
                            hint: 'في تقرير «النقص» اختر «عام جديد بأعداد الطلبة الحالية» لتقدير حاجة العام القادم.',
                            warning: 'لا تسلّم كتباً أثناء الجرد. إذا تغير رصيد كتاب بعد فتح الصفحة يُطلب عدّه من جديد.',
                            visualFlow: [
                                { name: 'العدّ', icon: '1️⃣' },
                                { name: 'الفرق وسببه', icon: '2️⃣' },
                                { name: 'التقارير', icon: '3️⃣' }
                            ],
                            prerequisites: [
                                'صلاحية المخزن الذي يُجرد'
                            ],
                            steps: [
                                'افتح «الجرد» واكتب العدد الموجود من كل كتاب. اترك ما لم تعدّه فارغاً.',
                                'اكتب سبب كل فرق، ثم اضغط «حفظ الجرد».',
                                'من «التقارير» افتح «أرصدة الفروع» أو «طلبة لم يستلموا» أو «النقص»، واطبع ما تحتاجه.'
                            ],
                            outputs: [
                                'رصيد مطابق للموجود',
                                'قائمة النقص والمطلوب طباعته'
                            ],
                            governance: 'الفرق وسببه واسم من جرد محفوظة في حركات الكتاب وفي سجل التدقيق.'
                        }
                    ],
                    get filteredProcedures() {
                        return this.procedures.filter(p => {
                            const matchSystem = this.activeSopSystem === 'all' || p.system === this.activeSopSystem;
                            const q = this.sopSearch.trim().toLowerCase();
                            const matchSearch = !q || 
                                p.code.toLowerCase().includes(q) || 
                                p.title.toLowerCase().includes(q) || 
                                p.systemName.toLowerCase().includes(q) || 
                                p.role.toLowerCase().includes(q) || 
                                p.objective.toLowerCase().includes(q);
                            return matchSystem && matchSearch;
                        });
                    }
                 };
    }
</script>
