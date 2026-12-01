package de.therapano.admin

import android.app.Application
import de.therapano.admin.data.Store

class App : Application() {
    override fun onCreate() { super.onCreate(); Store.init(this) }
}
