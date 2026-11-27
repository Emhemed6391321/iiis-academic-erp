            <div x-show="currentSection === 'matrix'" class="space-y-6" x-init="loadMatrix(); loadModuleStates()">
                <div class="p-6 md:p-8 rounded-[20px] border space-y-6 transition-all duration-300"
                     :class="darkMode ? 'bg-slate-900/60 border-slate-800 text-slate-100' : 'bg-white border-[#e8ebf2] text-slate-800 shadow-sm'">
                    
                    <!-- Header -->
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b pb-5"
                         :class="darkMode ? 'border-slate-800' : 'border-slate-100'">
                        <div class="flex items-center gap-3">
                            <div class="w-12 h-12 rounded-[14px] bg-indigo-500/10 text-indigo-500 flex items-center justify-center text-xl font-bold border border-indigo-500/20">
                                🔐
                            </div>
                            <div>
                                <h2 class="text-lg font-extrabold">مصفوفة الصلاحيات</h2>
                                <p class="text-xs text-slate-400">التحكم الدقيق بصلاحيات الوصول للأدوار الإدارية والأكاديمية مع التحديث الفوري</p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2">
                            <button @click="loadMatrix()" class="px-3.5 py-2 rounded-[12px] text-xs font-bold border transition-all flex items-center gap-1.5"
                                    :class="darkMode ? 'border-slate-700 bg-slate-800 hover:bg-slate-700' : 'border-slate-200 bg-slate-50 hover:bg-slate-100'">
                                <span>تحديث المصفوفة</span>
                            </button>
                        </div>
                    </div>

                    <!-- تفعيل وتعطيل الوحدات (المدير العام فقط): يرى كل الوحدات دائماً، ويحدد ما يراه بقية المستخدمين -->
                    <div x-show="isSuperAdmin" class="p-4 rounded-[14px] border space-y-3"
                         :class="darkMode ? 'bg-slate-800/40 border-slate-700/60' : 'bg-slate-50 border-slate-200'">
                        {{-- Owner request 2026-11-27: who sees the new studies-and-exams department. One permission (studies.access),
                             ticked per role here or in its row below; a holder types the department password once per session. --}}
                        <template x-if="matrixData.studies_department && matrixData.studies_department[0]">
                            <div data-studies-access-card class="p-3 rounded-[12px] border space-y-2"
                                 :class="darkMode ? 'bg-sky-950/30 border-sky-900' : 'bg-sky-50 border-sky-200'">
                                <div>
                                    <h3 class="text-sm font-extrabold" :class="darkMode ? 'text-sky-300' : 'text-sky-800'">من يدخل قسم الدراسة والامتحانات</h3>
                                    <p class="text-[11px]" :class="darkMode ? 'text-slate-300' : 'text-slate-600'">حدّد الأدوار التي يظهر لها القسم. صاحب الدور يكتب كلمة سر القسم مرة في كل جلسة، ثم يرى الخدمات التي له صلاحيتها في الوحدات أدناه. المدير العام يدخل دائماً.</p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <template x-for="role in rolesList.filter(r => r.name !== 'super_admin')" :key="'sa-' + role.id">
                                        <label class="flex items-center gap-1.5 cursor-pointer px-2 py-1 rounded-[8px] border text-[11px]"
                                               :class="darkMode ? 'border-slate-700 bg-slate-900/60' : 'border-slate-200 bg-white'">
                                            <input type="checkbox"
                                                   :checked="role.permissions && role.permissions.some(p => p.id === matrixData.studies_department[0].id)"
                                                   @change="toggleMatrixPermission(role.id, matrixData.studies_department[0].id, $event.target.checked, $event.target)"
                                                   class="rounded text-[#0284c7] focus:ring-[#0284c7] w-4 h-4">
                                            <span x-text="role.display_name || role.name"></span>
                                        </label>
                                    </template>
                                </div>
                            </div>
                        </template>
                        <div>
                            <h3 class="text-sm font-extrabold">تفعيل الوحدات وتعطيلها</h3>
                            <p class="text-[11px] text-slate-400">الوحدات الأربع أدناه شاشات قديمة مقفلة. الرصد والنتائج والوثائق صارت في قسم الدراسة والامتحانات، ودخوله من الاختيار أعلاه.</p>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                            <template x-for="m in moduleStates" :key="m.key">
                                <div class="flex items-center justify-between gap-3 p-3 rounded-[12px] border"
                                     :class="darkMode ? 'bg-slate-900/60 border-slate-700' : 'bg-white border-slate-200'">
                                    <div>
                                        <div class="text-xs font-bold" x-text="m.label"></div>
                                        <div class="text-[10px]" :class="m.locked ? 'text-amber-500' : 'text-emerald-500'"
                                             x-text="m.locked ? 'معطّلة لبقية المستخدمين (مقفلة)' : 'مفعّلة لبقية المستخدمين'"></div>
                                    </div>
                                    <button type="button" @click="toggleModuleLock(m.key)" disabled
                                            title="هذه الوحدة مغلقة بالكامل حالياً (قريباً) ولا يمكن تفعيلها قبل الافتتاح"
                                            class="cursor-not-allowed opacity-60"
                                            class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors"
                                            :class="m.locked ? 'bg-slate-400' : 'bg-emerald-500'"
                                            :aria-pressed="(!m.locked).toString()" :title="m.locked ? 'تفعيل الوحدة' : 'تعطيل الوحدة'">
                                        <span class="inline-block h-5 w-5 transform rounded-full bg-white transition-transform"
                                              :class="m.locked ? 'translate-x-0.5' : 'translate-x-5'"></span>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>

                    <!-- Roles Cards Summary -->
                    <!-- المسمى الوظيفي للدور: يُعدَّل هنا وينعكس على الصفات المعتمدة والتسكين والمستندات -->
                    <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
                        <template x-for="role in rolesList" :key="role.id">
                            <div class="p-3 rounded-[14px] border text-center"
                                 :class="darkMode ? 'bg-slate-800/40 border-slate-700/60' : 'bg-slate-50 border-slate-200'">
                                <template x-if="roleTitleEdit.id !== role.id">
                                    <div class="space-y-1">
                                        <div class="font-bold text-xs" x-text="role.display_name || role.name"></div>
                                        <div class="text-[10px] text-slate-400" x-text="(role.permissions ? role.permissions.length : 0) + ' صلاحية'"></div>
                                        <button type="button" @click="startRoleTitleEdit(role)"
                                                class="text-[10px] font-bold text-[#2b78a5] hover:underline">✏️ تعديل المسمى</button>
                                    </div>
                                </template>
                                <template x-if="roleTitleEdit.id === role.id">
                                    <div class="space-y-2">
                                        <input type="text" x-model="roleTitleEdit.value" maxlength="100"
                                               @keydown.enter.prevent="saveRoleTitle(role)"
                                               @keydown.escape="cancelRoleTitleEdit()"
                                               class="w-full p-1.5 rounded-[8px] text-xs font-bold border outline-none focus:border-[#2b78a5] text-center"
                                               :class="darkMode ? 'bg-slate-900 border-slate-700 text-white' : 'bg-white border-slate-300 text-slate-800'">
                                        <div class="flex items-center justify-center gap-1.5">
                                            <button type="button" @click="saveRoleTitle(role)" :disabled="roleTitleEdit.saving"
                                                    class="px-2.5 py-1 rounded-[8px] text-[10px] font-bold bg-[#2b78a5] text-white disabled:opacity-60">حفظ</button>
                                            <button type="button" @click="cancelRoleTitleEdit()"
                                                    class="px-2.5 py-1 rounded-[8px] text-[10px] font-bold border">إلغاء</button>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>

                    <!-- Permissions Table -->
                    <div class="space-y-6">
                        <template x-for="(perms, moduleName) in matrixData" :key="moduleName">
                            <div class="border rounded-[16px] overflow-hidden" :class="darkMode ? 'border-slate-800' : 'border-slate-200'">
                                <div class="px-4 py-2.5 font-bold text-xs flex items-center justify-between"
                                     :class="darkMode ? 'bg-slate-800/80 text-[#2b78a5]' : 'bg-slate-100 text-[#2b78a5]'">
                                    <span x-text="'وحدة: ' + matrixModuleLabel(moduleName)"></span>
                                    <span class="text-[10px] text-slate-400 font-mono" x-text="perms.length + ' وظيفة'"></span>
                                </div>
                                <div class="divide-y" :class="darkMode ? 'divide-slate-800' : 'divide-slate-200'">
                                    <template x-for="perm in perms" :key="perm.id">
                                        <div class="p-3 flex flex-col md:flex-row md:items-center justify-between gap-3 text-xs"
                                             :class="darkMode ? 'hover:bg-slate-800/30' : 'hover:bg-slate-50/60'">
                                            <!-- The name keeps its width; only the role columns scroll horizontally -->
                                            <div class="md:w-72 md:shrink-0">
                                                <div class="font-bold" x-text="perm.display_name || perm.code"></div>
                                                <div class="text-[10px] text-slate-400 font-mono" x-text="perm.code"></div>
                                            </div>
                                            <div class="flex items-center gap-3 md:flex-1 min-w-0 max-w-full overflow-x-auto pb-1">
                                                <template x-for="role in rolesList" :key="role.id">
                                                    <label class="flex shrink-0 items-center gap-1.5 whitespace-nowrap cursor-pointer px-2 py-1 rounded-[8px]"
                                                           :class="darkMode ? 'hover:bg-slate-800' : 'hover:bg-slate-200/50'">
                                                        <input type="checkbox"
                                                               :checked="role.permissions && role.permissions.some(p => p.id === perm.id)"
                                                               :disabled="role.name === 'super_admin'"
                                                               @change="toggleMatrixPermission(role.id, perm.id, $event.target.checked, $event.target)"
                                                               class="rounded text-[#2b78a5] focus:ring-[#2b78a5] w-4 h-4">
                                                        <span class="text-[10px] text-slate-400" x-text="role.display_name || role.name"></span>
                                                    </label>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>

                </div>
            </div>


            <!-- ========================================================= -->
            <!-- ========================================================= -->
            <!-- 8. سجل التدقيق (FORENSIC AUDIT) -->
            <!-- ========================================================= -->
